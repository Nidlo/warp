<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client for the official WhatsApp Cloud API (Graph API). Template names,
 * languages and categories come from config so they can change without a
 * deploy. Logs carry only the call and Meta's error code: never the token,
 * the recipient or the text.
 */
class WhatsappClient
{
    public function isConfigured(): bool
    {
        return filled(config('messaging.whatsapp.phone_number_id'))
            && filled(config('messaging.whatsapp.access_token'));
    }

    /** @return string The WhatsApp message id (wamid). */
    public function sendText(string $to, string $body): string
    {
        return $this->send('text', $to, [
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $body],
        ]);
    }

    /**
     * @param  string  $key  A key of `messaging.whatsapp.templates`.
     * @param  array<int, string>  $bodyParams
     * @return string The WhatsApp message id (wamid).
     */
    public function sendTemplate(string $to, string $key, array $bodyParams, ?string $buttonUrlParam = null): string
    {
        $components = [[
            'type' => 'body',
            'parameters' => array_map(fn (string $text) => ['type' => 'text', 'text' => $text], $bodyParams),
        ]];

        if ($buttonUrlParam !== null) {
            $components[] = [
                'type' => 'button',
                'sub_type' => 'url',
                'index' => '0',
                'parameters' => [['type' => 'text', 'text' => $buttonUrlParam]],
            ];
        }

        return $this->send('template', $to, [
            'type' => 'template',
            'template' => [...$this->template($key), 'components' => $components],
        ]);
    }

    /**
     * Sends a one-time code through the approved authentication template,
     * whose copy-code button carries the same code.
     *
     * @return string The WhatsApp message id (wamid).
     */
    public function sendAuthenticationCode(string $to, string $code): string
    {
        return $this->sendTemplate($to, 'verification_code', [$code], $code);
    }

    public function templateCategory(string $key): ?string
    {
        $category = config("messaging.whatsapp.templates.{$key}.category");

        return is_string($category) ? $category : null;
    }

    /** Estimated cost in micro-USD for one message of this pricing category. */
    public function costOf(string $category): int
    {
        return (int) config("messaging.whatsapp.costs.{$category}", 0);
    }

    /** @return array{name: string, language: array{code: string}} */
    private function template(string $key): array
    {
        $template = config("messaging.whatsapp.templates.{$key}");

        if (! is_array($template) || ! isset($template['name'], $template['language'])) {
            throw new WhatsappException('template', 0);
        }

        return ['name' => (string) $template['name'], 'language' => ['code' => (string) $template['language']]];
    }

    /** @param  array<string, mixed>  $message */
    private function send(string $method, string $to, array $message): string
    {
        if (! $this->isConfigured()) {
            throw new WhatsappException($method, 0);
        }

        $url = sprintf(
            'https://graph.facebook.com/%s/%s/messages',
            config('messaging.whatsapp.graph_version'),
            config('messaging.whatsapp.phone_number_id'),
        );

        try {
            $response = Http::withToken((string) config('messaging.whatsapp.access_token'))
                ->timeout(10)
                ->retry(2, 250, fn ($exception) => $exception instanceof ConnectionException, throw: false)
                ->asJson()
                ->post($url, [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => ltrim($to, '+'),
                    ...$message,
                ]);
        } catch (ConnectionException) {
            Log::warning('WhatsApp API unreachable', ['method' => $method]);

            throw new WhatsappException($method, 0);
        }

        $id = $response->json('messages.0.id');

        if (! $response->successful() || ! is_string($id)) {
            $metaCode = $response->json('error.code');
            $metaCode = is_int($metaCode) ? $metaCode : null;
            Log::warning('WhatsApp API call failed', ['method' => $method, 'status' => $response->status(), 'meta_code' => $metaCode]);

            throw new WhatsappException($method, $response->status(), $metaCode);
        }

        return $id;
    }
}
