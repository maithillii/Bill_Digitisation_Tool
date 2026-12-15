<?php
declare(strict_types=1);

class Gemini
{
    public static function extractBill(array $imageParts, array $corrections, array $languages): array
    {
        if (GEMINI_API_KEY === '' || str_starts_with(GEMINI_API_KEY, 'REPLACE_ME')) {
            throw new RuntimeException('GEMINI_API_KEY is not configured in API_Files/config.php');
        }

        $langList = $languages ? implode(', ', $languages) : 'en, hi';
        $correctionLines = [];
        foreach ($corrections as $row) {
            $hint = $row['merchant_hint'] ? " (merchant hint: {$row['merchant_hint']})" : '';
            $correctionLines[] = "- {$row['scope']}: \"{$row['raw_value']}\" → \"{$row['corrected_value']}\"{$hint}";
        }
        $correctionBlock = $correctionLines
            ? "Known corrections from prior edits (prefer these):\n" . implode("\n", $correctionLines)
            : 'No prior corrections.';

        $schemaHint = <<<JSON
{
  "merchant_name": "string|null",
  "bill_date": "YYYY-MM-DD|null",
  "currency": "INR",
  "detected_language": "en|hi|mixed|other",
  "subtotal": number|null,
  "tax": number|null,
  "total": number|null,
  "notes": "string|null",
  "field_confidence": {
    "merchant_name": "high|medium|low",
    "bill_date": "high|medium|low",
    "total": "high|medium|low"
  },
  "items": [
    {
      "item_name": "string",
      "quantity": number,
      "unit_price": number,
      "line_total": number,
      "confidence": "high|medium|low",
      "needs_review": boolean
    }
  ]
}
JSON;

        $prompt = <<<PROMPT
You are a bill digitisation engine. Read the handwritten or printed paper bill image(s).
Languages/scripts to expect: {$langList}. Keep item names in the original script when possible.
Normalize numbers to Western digits. Dates must be ISO YYYY-MM-DD when readable.
Do not invent prices. Use null when unclear. Mark low confidence / needs_review when unsure.
Images are ordered top-to-bottom for multi-page or long bills; merge into one bill.
{$correctionBlock}

Return ONLY valid JSON matching this shape:
{$schemaHint}
PROMPT;

        $parts = [['text' => $prompt]];
        foreach ($imageParts as $img) {
            $parts[] = [
                'inlineData' => [
                    'mimeType' => $img['mime'],
                    'data' => $img['base64'],
                ],
            ];
        }

        $body = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => $parts,
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'responseMimeType' => 'application/json',
            ],
        ];

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode(GEMINI_MODEL)
            . ':generateContent?key='
            . rawurlencode(GEMINI_API_KEY);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 90,
        ]);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno) {
            throw new RuntimeException('Gemini request failed: ' . $error);
        }
        if ($status < 200 || $status >= 300 || $raw === false) {
            throw new RuntimeException('Gemini HTTP ' . $status . ': ' . substr((string) $raw, 0, 500));
        }

        $decoded = json_decode($raw, true);
        $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (!$text) {
            throw new RuntimeException('Gemini returned no text content');
        }

        $parsed = json_decode($text, true);
        if (!is_array($parsed)) {
            throw new RuntimeException('Gemini returned invalid JSON');
        }

        return $parsed;
    }
}
