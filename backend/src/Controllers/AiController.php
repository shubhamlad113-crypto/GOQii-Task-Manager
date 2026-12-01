<?php
declare(strict_types=1);

namespace App\Controllers;

use App\{ApiException, Auth, Http};

/** Task 7: suggest a priority for a task via Claude, Gemini free tier, or built-in local triage. */
final class AiController
{
    private const SYSTEM = 'You triage software/work tasks. Reply with ONLY a JSON object, no prose and no markdown fences: '
        . '{"priority":"low"|"medium"|"high","reason":"<max 20 words>"}. '
        . 'high = urgent, blocking, security/payments/outage or hard deadline; low = nice-to-have or cosmetic; otherwise medium.';

    public function suggest(): never
    {
        Auth::user();
        $in = Http::body();
        $title = mb_substr(trim((string) ($in['title'] ?? '')), 0, 200);
        $desc = mb_substr(trim((string) ($in['description'] ?? '')), 0, 2000);
        $due = is_string($in['due_date'] ?? null) ? trim($in['due_date']) : '';
        if ($title === '') {
            throw new ApiException(422, 'Validation failed', ['title' => 'Title is required']);
        }

        if ($anthropicKey = getenv('ANTHROPIC_API_KEY')) {
            $res = self::askAnthropic($anthropicKey, $title, $desc);
            Http::json($res + ['provider' => 'anthropic']);
        }

        if ($geminiKey = getenv('GEMINI_API_KEY')) {
            $res = self::askGemini($geminiKey, $title, $desc);
            Http::json($res + ['provider' => 'gemini']);
        }

        Http::json(self::localTriage($title, $desc, $due) + ['provider' => 'local']);
    }

    private static function askAnthropic(string $key, string $title, string $desc): array
    {
        $payload = [
            'model' => getenv('ANTHROPIC_MODEL') ?: 'claude-sonnet-5-5',
            'max_tokens' => 150,
            'system' => self::SYSTEM,
            'messages' => [['role' => 'user', 'content' => "Title: $title\nDescription: $desc"]],
        ];
        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['content-type: application/json', "x-api-key: $key", 'anthropic-version: 2023-06-01'],
            CURLOPT_POSTFIELDS => json_encode($payload),
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code !== 200) {
            throw new ApiException(502, 'AI service unavailable');
        }

        $text = (string) (json_decode($raw, true)['content'][0]['text'] ?? '');
        return self::parseJsonResult($text);
    }

    private static function askGemini(string $key, string $title, string $desc): array
    {
        $model = getenv('GEMINI_MODEL') ?: 'gemini-2.5-flash';
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($key);
        $payload = [
            'systemInstruction' => ['parts' => [['text' => self::SYSTEM]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => "Title: $title\nDescription: $desc"]]]],
            'generationConfig' => ['maxOutputTokens' => 150, 'responseMimeType' => 'application/json'],
        ];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['content-type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code !== 200) {
            throw new ApiException(502, 'Gemini AI service unavailable');
        }

        $text = (string) (json_decode($raw, true)['candidates'][0]['content']['parts'][0]['text'] ?? '');
        return self::parseJsonResult($text);
    }

    private static function parseJsonResult(string $text): array
    {
        $text = trim(preg_replace('/^```(?:json)?|```$/m', '', $text));
        $parsed = json_decode($text, true);
        if (!is_array($parsed) || !in_array($parsed['priority'] ?? null, ['low', 'medium', 'high'], true)) {
            throw new ApiException(502, 'AI returned an unusable response');
        }
        return ['priority' => $parsed['priority'], 'reason' => mb_substr((string) ($parsed['reason'] ?? ''), 0, 200)];
    }

    private static function localTriage(string $title, string $desc, string $due): array
    {
        $text = strtolower("$title $desc");
        $highRe = '/\b(urgent|asap|critical|blocker|blocking|outage|down|crash|security|vulnerability|cve|auth|payment|billing|prod|production|hotfix|incident|deadline|p0|p1)\b/';
        $lowRe = '/\b(cosmetic|typo|nice[- ]to[- ]have|cleanup|polish|minor|docs?|readme|refactor|later|someday|color|spacing|icon)\b/';

        if (preg_match($highRe, $text, $m)) {
            return ['priority' => 'high', 'reason' => "Detected urgent/critical keyword ({$m[1]}) via local triage."];
        }

        if ($due !== '' && ($dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $due))) {
            $days = (int) (new \DateTimeImmutable('today'))->diff($dt)->format('%r%a');
            if ($days <= 2) {
                return ['priority' => 'high', 'reason' => $days < 0 ? 'Task is already past due date.' : 'Due within 48 hours.'];
            }
            if ($days >= 14 && preg_match($lowRe, $text)) {
                return ['priority' => 'low', 'reason' => 'Cosmetic/minor work with distant due date.'];
            }
        }

        if (preg_match($lowRe, $text, $m)) {
            return ['priority' => 'low', 'reason' => "Detected low-urgency keyword ({$m[1]}) via local triage."];
        }

        return ['priority' => 'medium', 'reason' => 'Standard work item with no urgent or cosmetic signals.'];
    }
}
