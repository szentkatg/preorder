<?php

namespace App\Services\Partner;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

class ErpOrderApiFailure
{
    /**
     * Only return allowlisted descriptions, never exception messages, URLs or headers.
     * Code meanings: https://curl.se/libcurl/c/libcurl-errors.html
     */
    public function describe(Throwable $exception, string $authorization): array
    {
        $messages = [];
        $handlerErrors = [];
        $handlerErrno = null;
        $messageErrno = null;
        $network = false;
        for ($current = $exception, $depth = 0; $current !== null && $depth < 10; $current = $current->getPrevious(), $depth++) {
            $network = $network || $current instanceof ConnectionException || $current instanceof ConnectException;
            $message = $this->classificationText($current->getMessage(), $authorization);
            $messages[] = $message;
            if ($messageErrno === null && preg_match('/\bcurl error\s+(\d{1,3})\s*:/i', $message, $match)) {
                $messageErrno = (int) $match[1];
            }
            if ($current instanceof ConnectException || $current instanceof RequestException) {
                $context = $current->getHandlerContext();
                if (isset($context['errno']) && is_int($context['errno']) && $context['errno'] > 0 && $context['errno'] < 1000) {
                    $handlerErrno = $context['errno'];
                }
                if (is_string($context['error'] ?? null) && trim($context['error']) !== '') {
                    $handlerErrors[] = $this->classificationText($context['error'], $authorization);
                }
            }
        }
        $errno = $handlerErrno ?? $messageErrno;
        $text = implode(' ', $handlerErrors ?: $messages);
        // A cURL 7 is not necessarily a refusal: only say refused with explicit evidence.
        $reason = match ($errno) {
            5 => 'proxy_dns',
            6 => 'dns',
            7 => str_contains($text, 'connection refused') ? 'refused' : 'connect',
            28 => 'timeout',
            35 => 'tls',
            51, 60 => 'certificate',
            77 => 'ca_certificate',
            52 => 'empty_reply',
            55 => 'send',
            56 => 'receive',
            default => $this->fallbackReason($network, $text),
        };

        return ['reason' => $reason, 'curl_errno' => $errno,
            'message' => __('partner.erp_api_error_'.$reason).($errno !== null ? ' (cURL '.$errno.').' : '.').' '.__('partner.erp_api_uncertain')];
    }

    private function fallbackReason(bool $network, string $text): string
    {
        if (! $network) {
            return 'processing';
        }

        return match (true) {
            str_contains($text, 'connection refused') => 'refused',
            str_contains($text, 'timed out'), str_contains($text, 'timeout') => 'timeout',
            str_contains($text, 'could not resolve host'), str_contains($text, 'getaddrinfo failed') => 'dns',
            str_contains($text, 'certificate verify failed'), str_contains($text, 'ssl certificate problem') => 'certificate',
            default => 'network',
        };
    }

    private function classificationText(string $text, string $authorization): string
    {
        $secrets = [$authorization];
        if (str_contains($authorization, ' ')) {
            $secrets[] = substr($authorization, strpos($authorization, ' ') + 1);
        }
        foreach (array_filter($secrets) as $secret) {
            $text = str_replace([$secret, rawurlencode($secret), urlencode($secret)], '[redacted]', $text);
        }

        // Keep URL query values out of the classifier as well as out of its output.
        return strtolower(substr(preg_replace('~https?://\S+~i', '[url]', $text) ?? '', 0, 4096));
    }
}
