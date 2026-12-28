<?php

declare(strict_types=1);

namespace VonNeumannGame\Service;

/** Fixed origin, no redirects and no response bodies or credentials in logs. */
final class OthersControlClient
{
    public function __construct(private readonly array $config)
    {
        if (!preg_match('~^https://[a-zA-Z0-9._-]+(?::[0-9]+)?$~D', $config['baseUrl'] ?? '')
            || !preg_match('/^[!-~]+$/D', $config['secret'] ?? '') || !is_readable($config['caFile'] ?? '')) {
            throw new \RuntimeException('Invalid Others Control HTTPS configuration.');
        }
    }

    public function __invoke(string $method, string $path, ?array $payload = null, ?string $key = null): array
    {
        $curl = curl_init($this->config['baseUrl'].$path);
        $headers = ['Accept: application/json'];
        if (!str_starts_with($path,'/health/')) { $headers[] = 'Authorization: Bearer '.$this->config['secret']; }
        if ($key !== null) { $headers[] = 'Idempotency-Key: '.$key; }
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($payload,JSON_THROW_ON_ERROR));
        }
        if (!empty($this->config['resolveAddress'])) {
            $ip = $this->config['resolveAddress'];
            if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) {
                throw new \RuntimeException('Invalid Others Control address.');
            }
            $url = parse_url($this->config['baseUrl']);
            curl_setopt($curl,CURLOPT_RESOLVE,[$url['host'].':'.($url['port'] ?? 443).':'.$ip]);
        }
        curl_setopt_array($curl,[
            CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>$headers, CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CAINFO=>$this->config['caFile'], CURLOPT_CONNECTTIMEOUT=>2, CURLOPT_TIMEOUT=>5,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        $data = is_string($body) ? json_decode($body,true,16) : null;
        return [$status,is_array($data) ? $data : []];
    }
}
