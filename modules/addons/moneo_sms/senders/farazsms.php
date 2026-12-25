<?php

declare(strict_types=1);

class farazsms extends MoneoSms implements SmsSenderInterface
{
    private const BASE_URL = 'https://api.farazsms.com';

    public function __construct(string $message, string $gsmnumber)
    {
        $this->message   = $this->utilmessage($message);
        $this->gsmnumber = $this->utilgsmnumber($gsmnumber);
    }

    public function send(): array
    {
        $log   = [];
        $error = [];
        $msgid = null;

        if ($this->gsmnumber === 'numbererror') {
            $log[]   = 'Number format error: ' . $this->gsmnumber;
            $error[] = 'Number format error: ' . $this->gsmnumber;
            return ['log' => $log, 'error' => $error, 'msgid' => $msgid];
        }

        $params  = $this->getParams();
        $apiKey  = trim((string) ($params->apikey ?? ''));
        $sender  = trim((string) ($params->linenumber ?? $params->senderid ?? ''));
        $to      = $this->gsmnumber;
        $message = $this->message;

        if ($apiKey === '' || $sender === '') {
            $log[]   = 'Faraz SMS API key or line number is missing';
            $error[] = 'Faraz SMS API key or line number is missing';
            return ['log' => $log, 'error' => $error, 'msgid' => $msgid];
        }

        $payload = json_encode([
            'text'          => $message,
            'recipients'    => [$to],
            'line_number'   => $sender,
            'number_format' => 'english',
        ], JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            $log[]   = 'Could not encode Faraz SMS request payload';
            $error[] = 'Could not encode Faraz SMS request payload';
            return ['log' => $log, 'error' => $error, 'msgid' => $msgid];
        }

        $url   = self::BASE_URL . '/ws/v1/sms/simple';
        $log[] = 'Request URL: ' . $url;

        $result = $this->curlPost($url, $payload, [
            'Api-Key: ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ]);

        if ($result === false) {
            $log[]   = 'Could not connect to Faraz SMS API';
            $error[] = 'Could not connect to Faraz SMS API';
            return ['log' => $log, 'error' => $error, 'msgid' => $msgid];
        }

        $log[]   = 'Server response: ' . $result;
        $decoded = json_decode($result, true);

        if (!is_array($decoded)) {
            $log[]   = 'Failed to send. Response: ' . $result;
            $error[] = 'Failed to send. Response: ' . $result;
            return ['log' => $log, 'error' => $error, 'msgid' => $msgid];
        }

        $status     = (string) ($decoded['status'] ?? '');
        $sendStatus = (string) ($decoded['data']['status'] ?? '');
        $failedSend = in_array($sendStatus, ['insufficient-balance', 'cancelled', 'rejected'], true);

        if ($status === 'success' && !$failedSend) {
            $log[] = 'Message sent.';
            $msgid = isset($decoded['data']['id']) ? (string) $decoded['data']['id'] : null;
            $log[] = 'Message ID: ' . ($msgid ?? 'N/A');
        } else {
            $reason  = (string) ($decoded['message'] ?? '');
            $reason  = $reason !== '' ? $reason : ($sendStatus !== '' ? $sendStatus : $result);
            $log[]   = 'Failed to send. Error: ' . $reason;
            $error[] = 'Failed to send. Error: ' . $reason;
        }

        return ['log' => $log, 'error' => $error, 'msgid' => $msgid];
    }

    public function balance(): ?string
    {
        $params = $this->getParams();
        $apiKey = trim((string) ($params->apikey ?? ''));
        if ($apiKey === '') {
            return null;
        }

        $result = $this->apiGet('/ws/v1/account/balance', $apiKey);
        if ($result === false) {
            return null;
        }

        $decoded = json_decode($result, true);
        if (!is_array($decoded) || ($decoded['status'] ?? '') !== 'success') {
            return null;
        }

        $amount = $decoded['data']['balanceAmount'] ?? null;
        $count  = $decoded['data']['balanceCount'] ?? null;
        if ($amount === null && $count === null) {
            return null;
        }

        $parts = [];
        if ($amount !== null) {
            $parts[] = (string) $amount;
        }
        if ($count !== null) {
            $parts[] = (string) $count . ' SMS';
        }

        return implode(' | ', $parts);
    }

    public function report(string $msgId): ?string
    {
        $params = $this->getParams();
        $apiKey = trim((string) ($params->apikey ?? ''));
        if ($apiKey === '' || $msgId === '') {
            return null;
        }

        $result = $this->apiGet('/ws/v1/send_request/' . rawurlencode($msgId), $apiKey);
        if ($result === false) {
            return null;
        }

        $decoded = json_decode($result, true);
        if (!is_array($decoded) || ($decoded['status'] ?? '') !== 'success') {
            return 'error';
        }

        $sendStatus = (string) ($decoded['data']['sendRequest']['status'] ?? $decoded['data']['status'] ?? '');

        return match ($sendStatus) {
            'sent', 'delivered' => 'success',
            'in-queue', 'init', 'pending-approval', 'not-started' => 'pending',
            'send-failure', 'delivery-failure', 'system-error', 'blacklist',
            'insufficient-balance', 'cancelled', 'rejected' => 'error',
            default => $sendStatus !== '' ? $sendStatus : 'pending',
        };
    }

    public function utilgsmnumber(string $number): string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';

        if (str_starts_with($digits, '0098')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '98') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $digits = '0' . $digits;
        }

        if (!preg_match('/^09\d{9}$/', $digits)) {
            return 'numbererror';
        }

        return $digits;
    }

    public function utilmessage(string $message): string
    {
        return $message;
    }

    private function apiGet(string $path, string $apiKey): string|false
    {
        $ch = curl_init(self::BASE_URL . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Api-Key: ' . $apiKey,
            'Accept: application/json',
        ]);

        $result = curl_exec($ch);
        if (curl_errno($ch)) {
            $this->addLog('cURL error: ' . curl_error($ch));
            curl_close($ch);
            return false;
        }

        curl_close($ch);

        return $result === false ? false : (string) $result;
    }
}

return [
    'value'  => 'farazsms',
    'label'  => 'Faraz SMS',
    'fields' => ['apikey', 'linenumber'],
];
