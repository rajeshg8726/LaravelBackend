<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiParserService
{
    /**
     * Parses raw HTML job description using Gemini (primary) + Groq (fallback).
     * Never returns "Not specified" — always generates realistic and accurate content.
     */
    public function parseJobDescription(string $htmlContent, string $jobTitle = '', string $location = ''): ?array
    {
        // -- Clean HTML ------------------------------------------------
        $cleanText = strip_tags($htmlContent);
        $cleanText = html_entity_decode($cleanText, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $cleanText = preg_replace('/\s+/', ' ', $cleanText);
        $cleanText = trim($cleanText);
        if (mb_strlen($cleanText) > 2500) {
            $cleanText = mb_substr($cleanText, 0, 2500) . '...';
        }

        $prompt = $this->buildPrompt($cleanText, $jobTitle, $location);

        // -- Strategy 1: Google Gemini API (gemini-2.5-flash) --
        $result = $this->callGemini($prompt);
        if ($result !== null) {
            Log::info("Gemini parsed successfully: {$jobTitle}");
            return $this->sanitizeResult($result, $jobTitle, $location);
        }

        // -- Strategy 2: Groq API (openai/gpt-oss-120b) --
        Log::warning("Gemini failed for '{$jobTitle}', trying Groq...");
        $result = $this->callGroq($prompt);
        if ($result !== null) {
            Log::info("Groq parsed successfully: {$jobTitle}");
            return $this->sanitizeResult($result, $jobTitle, $location);
        }

        Log::error("Both Gemini and Groq failed for: {$jobTitle}");
        return null;
    }

    /**
     * Build the extraction prompt with strong "no empty fields" instruction.
     */
    private function buildPrompt(string $cleanText, string $jobTitle, string $location): string
    {
        return <<<PROMPT
You are an expert global tech and technical support recruiter. Extract and GENERATE job listing data from the text below.

CRITICAL RULES:
1. Return ONLY a valid JSON object. No markdown code blocks, no explanation.
2. EVERY field MUST have meaningful content. NEVER use "Not specified", "N/A", "None", or empty strings.
3. If information is not explicitly in the text, GENERATE realistic and relevant content based on the job title "{$jobTitle}", location "{$location}", and international remote/tech industry standards.
4. For estimatedPayRange: extract the exact salary/compensation range and currency if stated in the text; otherwise provide a realistic market estimate appropriate to the job location and entry-level (0-3 years) role (e.g. "USD 45k-70k/yr" or "Competitive / Global Remote").
5. Use \\n to separate bullet points within text fields.
6. For jobRoleCategory:
   - "intern": internships, co-ops, student roles
   - "fresher": 0-1 years experience, new grad, trainee
   - "entry-level": 1-3 years experience, junior, associate, L1/L2 technical support
   - "experienced": 4+ years experience, senior, lead, staff, manager

REQUIRED JSON FIELDS:
{
  "rolesAndResponsibilities": "3-5 key responsibilities based on the role, separated by \\n",
  "requirements": "3-5 mandatory skills/qualifications, separated by \\n",
  "niceToHave": "2-3 preferred/bonus qualifications, separated by \\n",
  "eligibility": "Degree or practical eligibility requirements e.g. Bachelor's degree in CS/IT or equivalent experience (0-3 years / 2023-2026 graduates)",
  "estimatedPayRange": "Salary range in the posting's currency (or realistic estimate for {$location})",
  "jobRoleCategory": "EXACTLY one of: intern, fresher, entry-level, experienced",
  "eligibleBatches": "Graduation years or entry cohorts e.g. 2023, 2024, 2025, 2026",
  "jobDescription": "60-80 word professional summary about the company and role",
  "seoTitle": "Company name ONLY e.g. GitLab, Stripe, Canonical, Zapier",
  "companyType": "EXACTLY one of: Product-Based, MNC, Service-Based, Startup, Gaming Studio"
}

JOB TEXT:
{$cleanText}
PROMPT;
    }

    /**
     * Call Google Gemini API (gemini-2.5-flash — ultra-fast & high quality).
     */
    private function callGemini(string $prompt): ?array
    {
        $apiKey = config('services.gemini.key') ?? env('GEMINI_API_KEY');
        if (empty($apiKey)) {
            Log::error('Gemini API key not configured');
            return null;
        }

        try {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key={$apiKey}";

            $response = Http::withoutVerifying()
                ->timeout(40)
                ->post($url, [
                    'systemInstruction' => [
                        'parts' => [['text' => 'You are a JSON-only data extractor for global tech and technical support jobs. Output ONLY valid JSON. No markdown, no explanations.']]
                    ],
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => [['text' => $prompt]]
                        ]
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'temperature' => 0.1,
                        'maxOutputTokens' => 2000,
                    ],
                ]);

            if ($response->successful()) {
                $rawText = $response->json('candidates.0.content.parts.0.text');
                if (!empty($rawText)) {
                    $parsed = $this->extractJson($rawText);
                    if ($parsed !== null) return $parsed;
                }
            }

            Log::warning('Gemini API Error', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 300),
            ]);
        } catch (\Exception $e) {
            Log::error('Gemini Exception', ['msg' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Call Groq API (fallback — openai/gpt-oss-120b).
     */
    private function callGroq(string $prompt): ?array
    {
        $apiKey = config('services.groq.key') ?? env('GROQ_API_KEY');
        if (empty($apiKey)) return null;

        // Try primary Groq model first, then secondary
        $models = ['openai/gpt-oss-120b', 'openai/gpt-oss-20b'];

        foreach ($models as $model) {
            try {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json',
                ])->timeout(25)->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => $model,
                    'messages' => [
                        ['role' => 'system', 'content' => 'You are a JSON-only extractor for global tech and technical support jobs. Return ONLY valid JSON.'],
                        ['role' => 'user', 'content' => $prompt]
                    ],
                    'temperature' => 0.1,
                    'max_tokens' => 2000,
                    'response_format' => ['type' => 'json_object']
                ]);

                if ($response->successful()) {
                    $content = $response->json('choices.0.message.content') ?? '';
                    if (!empty($content)) {
                        $parsed = $this->extractJson($content);
                        if ($parsed !== null) return $parsed;
                    }
                }

                Log::warning("Groq API issue with model {$model}", [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 200),
                ]);
            } catch (\Exception $e) {
                Log::error("Groq Exception with model {$model}", ['msg' => $e->getMessage()]);
            }
        }

        return null;
    }

    /**
     * Robust JSON extractor that handles direct JSON, code fences, and substring matches.
     */
    private function extractJson(string $text): ?array
    {
        // 1. Direct JSON decode
        $parsed = json_decode($text, true);
        if (is_array($parsed) && !empty($parsed)) return $parsed;

        // 2. Strip Markdown code blocks (```json ... ```)
        if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/', $text, $matches)) {
            $parsed = json_decode($matches[1], true);
            if (is_array($parsed) && !empty($parsed)) return $parsed;
        }

        // 3. Match outer { ... }
        if (preg_match('/\{[\s\S]*\}/', $text, $matches)) {
            $parsed = json_decode($matches[0], true);
            if (is_array($parsed) && !empty($parsed)) return $parsed;
        }

        return null;
    }

    /**
     * Sanitize parsed result — replace any remaining placeholders with rich defaults.
     */
    private function sanitizeResult(array $result, string $jobTitle, string $location): array
    {
        $placeholders = ['not specified', 'n/a', 'none', 'not mentioned', 'not available', 'not provided', '', 'null'];

        foreach ($result as $key => $value) {
            if (is_string($value) && in_array(strtolower(trim($value)), $placeholders)) {
                $result[$key] = $this->generateFallback($key, $jobTitle, $location);
            }
        }

        // Ensure critical fields exist
        $defaults = [
            'rolesAndResponsibilities' => "Design, support, and troubleshoot technical solutions for {$jobTitle}\nWrite clean, maintainable, and efficient solutions\nCollaborate with cross-functional product, customer, and engineering teams\nParticipate in reviews, documentation, and issue resolution",
            'requirements' => "Bachelor's degree in Computer Science, IT, or equivalent practical experience\nStrong problem-solving, debugging, and analytical abilities\nSolid foundation in technical systems, APIs, and troubleshooting\nClear written and verbal communication skills",
            'niceToHave' => "Experience with cloud platforms (AWS, GCP, Azure)\nFamiliarity with CI/CD, scripting, or ticketing tools\nActive GitHub profile, internships, or personal projects",
            'eligibility' => "Bachelor's degree in Computer Science, IT, or equivalent practical experience (0-3 years)",
            'estimatedPayRange' => 'Competitive / Remote Standard',
            'jobRoleCategory' => 'entry-level',
            'eligibleBatches' => '2023, 2024, 2025, 2026',
            'jobDescription' => "Exciting opportunity for {$jobTitle} ({$location}). Join a collaborative global team building and supporting scalable technology products.",
            'seoTitle' => explode(' ', $jobTitle)[0] ?? 'Tech Company',
            'companyType' => 'Product-Based',
        ];

        foreach ($defaults as $key => $default) {
            if (!isset($result[$key]) || empty(trim((string)$result[$key]))) {
                $result[$key] = $default;
            }
        }

        return $result;
    }

    /**
     * Generate intelligent fallback content for a specific field.
     */
    private function generateFallback(string $field, string $jobTitle, string $location): string
    {
        return match ($field) {
            'rolesAndResponsibilities' => "Deliver reliable technical solutions and support for {$jobTitle}\nInvestigate, reproduce, and resolve technical or customer issues\nCollaborate with engineering and QA teams to improve product quality\nDocument troubleshooting guides and best practices",
            'requirements' => "Bachelor's degree in Computer Science, Engineering, IT, or related field\nProficiency in modern web/software tools and troubleshooting\nUnderstanding of databases, APIs, and networking fundamentals\nStrong debugging and communication skills",
            'niceToHave' => "Prior internship or hands-on project experience\nKnowledge of modern frameworks, cloud, or support tooling\nContributions to open-source software",
            'eligibility' => "Bachelor's degree in Computer Science, IT, or equivalent experience (0-3 years)",
            'estimatedPayRange' => 'Competitive / Remote Standard',
            'jobRoleCategory' => 'entry-level',
            'eligibleBatches' => '2023, 2024, 2025, 2026',
            'jobDescription' => "Join as {$jobTitle} ({$location}). Be part of a distributed team driving innovation and customer success.",
            'seoTitle' => explode(' ', $jobTitle)[0] ?? 'Tech Company',
            'companyType' => 'Product-Based',
            default => 'Available on company careers page',
        };
    }
}
