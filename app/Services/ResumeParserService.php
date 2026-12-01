<?php

namespace App\Services;

use Exception;
use Horsefly\Applicant;
use Horsefly\JobCategory;
use Horsefly\JobTitle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpWord\IOFactory;
use ZipArchive;

/**
 * Reads a resume (PDF / DOCX / DOC / TXT) with Gemini and maps it onto the
 * fields required by ApplicantController@store.
 */
class ResumeParserService
{
    /**
     * @return array{data: array, warnings: array}
     */
    public function parse(UploadedFile $file): array
    {
        $apiKey = config('services.gemini.key');
        if (empty($apiKey)) {
            throw new Exception('GEMINI_API_KEY is not configured.');
        }

        $categories = JobCategory::where('is_active', 1)->orderBy('name')->get(['id', 'name']);
        $titles = JobTitle::where('is_active', 1)->orderBy('name')->get(['id', 'name', 'type', 'job_category_id']);

        $parts = [['text' => $this->buildPrompt($categories, $titles)]];
        $parts[] = $this->buildResumePart($file);

        $model = config('services.gemini.model', 'gemini-2.5-flash');

        $response = Http::timeout((int) config('services.gemini.timeout', 90))
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'contents' => [['role' => 'user', 'parts' => $parts]],
                'generationConfig' => [
                    'temperature' => 0,
                    'responseMimeType' => 'application/json',
                    'responseSchema' => $this->responseSchema(),
                ],
            ]);

        if ($response->failed()) {
            Log::error('Resume AI parse failed', ['status' => $response->status(), 'body' => $response->body()]);
            throw new Exception('AI service error (' . $response->status() . '). Please try again.');
        }

        $raw = $response->json('candidates.0.content.parts.0.text');
        $parsed = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($parsed)) {
            Log::warning('Resume AI returned unparseable output', ['raw' => $raw]);
            throw new Exception('AI could not read this resume. Please fill the form manually.');
        }

        return $this->normalize($parsed, $categories, $titles);
    }

    /* ------------------------------------------------------------------ */

    private function buildResumePart(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $path = $file->getRealPath();

        // PDFs go to Gemini as-is: it handles layout and scanned pages itself.
        if ($ext === 'pdf') {
            return ['inline_data' => [
                'mime_type' => 'application/pdf',
                'data' => base64_encode(file_get_contents($path)),
            ]];
        }

        $text = match ($ext) {
            'docx' => $this->docxText($path),
            'doc' => $this->docText($path),
            'txt' => file_get_contents($path),
            default => throw new Exception('Unsupported file type: ' . $ext),
        };

        $text = trim(preg_replace("/[ \t]+/", ' ', (string) $text));
        if (mb_strlen($text) < 20) {
            throw new Exception('Could not extract text from this file. Try uploading it as PDF.');
        }

        return ['text' => "RESUME TEXT:\n" . mb_substr($text, 0, 60000)];
    }

    private function docxText(string $path): string
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new Exception('Unable to open DOCX file.');
        }
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        $xml = str_replace(['</w:p>', '<w:br/>', '<w:tab/>'], ["\n", "\n", "\t"], $xml);

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function docText(string $path): string
    {
        try {
            $phpWord = IOFactory::load($path, 'MsDoc');
            $text = '';
            foreach ($phpWord->getSections() as $section) {
                $text .= $this->elementText($section) . "\n";
            }
            if (mb_strlen(trim($text)) >= 20) {
                return $text;
            }
        } catch (\Throwable $e) {
            Log::info('MsDoc reader failed, falling back to raw extraction: ' . $e->getMessage());
        }

        // Fallback: pull printable runs out of the binary.
        $bin = file_get_contents($path);
        preg_match_all('/[\x20-\x7E\r\n\t]{4,}/', $bin, $m);

        return implode("\n", $m[0]);
    }

    private function elementText($element): string
    {
        if (method_exists($element, 'getElements')) {
            $out = '';
            foreach ($element->getElements() as $child) {
                $out .= $this->elementText($child);
            }
            return $out . "\n";
        }
        if (method_exists($element, 'getText')) {
            $t = $element->getText();
            return is_string($t) ? $t . ' ' : '';
        }
        return '';
    }

    private function buildPrompt($categories, $titles): string
    {
        $catList = $categories->map(fn($c) => "{$c->id}: {$c->name}")->implode("\n");
        $titleList = $titles->map(fn($t) => "{$t->id}: {$t->name} (category_id={$t->job_category_id}, type={$t->type})")->implode("\n");

        return <<<PROMPT
You are an HR data-entry assistant for a UK recruitment CRM. Read the attached resume/CV and extract the candidate's details.

Rules:
- Only use information present in the resume. Use null when a value is not found. Never invent emails, phones or postcodes.
- applicant_phone: the candidate's main mobile number, UK format, digits only, starting with 0 (e.g. 07123456789). Convert +44 to 0.
- applicant_phone_secondary: a second mobile, if any. applicant_landline: a landline (01/02/03 numbers), if any.
- applicant_postcode: the candidate's UK postcode from their address (e.g. "SW1A 1AA"). If only an outward code is present (e.g. "M1"), return that.
- gender: "m", "f" or "u" (unknown). Only infer from explicit statements or clear titles (Mr/Mrs/Ms); otherwise "u".
- job_category_id: pick the best match from JOB CATEGORIES below based on the candidate's profession.
- job_title_id: pick the best match from JOB TITLES below. It MUST belong to the chosen job_category_id.
- job_type: "specialist" or "regular" — use the type of the chosen job title.
- have_nursing_home_experience: true only if the resume shows work in a nursing home / care home; otherwise false.
- applicant_experience: a concise summary of work experience (roles, employers, years, key skills, qualifications/registrations such as NMC PIN), max ~1200 characters.
- applicant_notes: one short sentence (max 200 characters) summarising the candidate for a recruiter.

JOB CATEGORIES (id: name):
{$catList}

JOB TITLES (id: name):
{$titleList}
PROMPT;
    }

    private function responseSchema(): array
    {
        $str = ['type' => 'STRING', 'nullable' => true];
        $int = ['type' => 'INTEGER', 'nullable' => true];

        return [
            'type' => 'OBJECT',
            'properties' => [
                'applicant_name' => $str,
                'applicant_email' => $str,
                'applicant_email_secondary' => $str,
                'applicant_phone' => $str,
                'applicant_phone_secondary' => $str,
                'applicant_landline' => $str,
                'applicant_postcode' => $str,
                'gender' => ['type' => 'STRING', 'enum' => ['m', 'f', 'u']],
                'job_category_id' => $int,
                'job_title_id' => $int,
                'job_type' => ['type' => 'STRING', 'enum' => ['specialist', 'regular'], 'nullable' => true],
                'have_nursing_home_experience' => ['type' => 'BOOLEAN'],
                'applicant_experience' => $str,
                'applicant_notes' => $str,
            ],
            'required' => ['applicant_name', 'gender', 'have_nursing_home_experience'],
        ];
    }

    private function normalize(array $p, $categories, $titles): array
    {
        $warnings = [];

        $data = [
            'applicant_name' => $this->clean($p['applicant_name'] ?? null),
            'applicant_email' => $this->email($p['applicant_email'] ?? null),
            'applicant_email_secondary' => $this->email($p['applicant_email_secondary'] ?? null),
            'applicant_phone' => $this->phone($p['applicant_phone'] ?? null),
            'applicant_phone_secondary' => $this->phone($p['applicant_phone_secondary'] ?? null),
            'applicant_landline' => $this->phone($p['applicant_landline'] ?? null),
            'applicant_postcode' => ($pc = $this->clean($p['applicant_postcode'] ?? null)) ? strtoupper($pc) : null,
            'gender' => in_array($p['gender'] ?? null, ['m', 'f', 'u'], true) ? $p['gender'] : 'u',
            'job_category_id' => null,
            'job_title_id' => null,
            'job_type' => in_array($p['job_type'] ?? null, ['specialist', 'regular'], true) ? $p['job_type'] : null,
            'have_nursing_home_experience' => !empty($p['have_nursing_home_experience']) ? 1 : 0,
            'applicant_experience' => $this->clean($p['applicant_experience'] ?? null),
            'applicant_notes' => ($n = $this->clean($p['applicant_notes'] ?? null)) ? mb_substr($n, 0, 200) : null,
        ];

        // Secondary values must differ from primary ones.
        if ($data['applicant_email_secondary'] === $data['applicant_email']) {
            $data['applicant_email_secondary'] = null;
        }
        if ($data['applicant_phone_secondary'] === $data['applicant_phone']) {
            $data['applicant_phone_secondary'] = null;
        }
        if (in_array($data['applicant_landline'], [$data['applicant_phone'], $data['applicant_phone_secondary']], true)) {
            $data['applicant_landline'] = null;
        }

        // Only accept IDs that exist and fit together.
        $catId = (int) ($p['job_category_id'] ?? 0);
        if ($categories->contains('id', $catId)) {
            $data['job_category_id'] = $catId;
        }
        $title = $titles->firstWhere('id', (int) ($p['job_title_id'] ?? 0));
        if ($title && (!$data['job_category_id'] || $title->job_category_id == $data['job_category_id'])) {
            $data['job_title_id'] = $title->id;
            $data['job_category_id'] = $title->job_category_id;
            if (in_array($title->type, ['specialist', 'regular'], true)) {
                $data['job_type'] = $title->type;
            }
        }

        foreach (['applicant_name' => 'name', 'applicant_email' => 'email', 'applicant_phone' => 'phone', 'applicant_postcode' => 'postcode', 'job_title_id' => 'job title'] as $key => $label) {
            if (empty($data[$key])) {
                $warnings[] = "Could not find the {$label} in the resume — please fill it in.";
            }
        }

        // Duplicate hints (store() will reject them anyway, this just tells the user early).
        if ($data['applicant_email'] && Applicant::where('applicant_email', $data['applicant_email'])->exists()) {
            $warnings[] = "An applicant with email {$data['applicant_email']} already exists.";
        }
        $phones = array_filter([$data['applicant_phone'], $data['applicant_phone_secondary'], $data['applicant_landline']]);
        if ($phones) {
            $dup = Applicant::where(function ($q) use ($phones) {
                $q->whereIn('applicant_phone', $phones)
                    ->orWhereIn('applicant_phone_secondary', $phones)
                    ->orWhereIn('applicant_landline', $phones);
            })->first(['id', 'applicant_name']);
            if ($dup) {
                $warnings[] = "A phone number matches existing applicant #{$dup->id} ({$dup->applicant_name}).";
            }
        }

        return ['data' => $data, 'warnings' => $warnings];
    }

    private function clean($v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $v = trim($v);
        return ($v === '' || strtolower($v) === 'null') ? null : $v;
    }

    private function email($v): ?string
    {
        $v = $this->clean($v);
        $v = $v ? strtolower($v) : null;
        return ($v && filter_var($v, FILTER_VALIDATE_EMAIL)) ? $v : null;
    }

    private function phone($v): ?string
    {
        $v = $this->clean($v);
        if (!$v) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $v);
        if (str_starts_with($digits, '0044')) {
            $digits = '0' . substr($digits, 4);
        } elseif (str_starts_with($digits, '44') && strlen($digits) >= 12) {
            $digits = '0' . substr($digits, 2);
        } elseif (strlen($digits) === 10 && $digits[0] !== '0') {
            $digits = '0' . $digits;
        }
        return $digits !== '' ? $digits : null;
    }
}
