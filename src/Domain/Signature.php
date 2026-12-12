<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * LiqPay request and callback signature:
 * base64(hash(private_key . data . private_key)), raw binary digest.
 */
final class Signature
{
    /**
     * @param array<string, mixed> $params
     */
    public static function encode(array $params): string
    {
        return base64_encode(json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Decodes a received `data` string. The signature must be checked on the
     * string as received, before this call.
     *
     * @return array<string, mixed>
     */
    public static function decode(string $data): array
    {
        $json = base64_decode($data, true);

        if ($json === false || $json === '') {
            throw new DomainException('LiqPay data is not valid base64.');
        }

        try {
            $payload = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DomainException('LiqPay data is not valid JSON.');
        }

        if (! is_array($payload) || array_is_list($payload)) {
            throw new DomainException('LiqPay data is not a JSON object.');
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    public static function sign(string $data, string $privateKey, ApiVersion $version = ApiVersion::V7): string
    {
        // Raw binary digest, then base64. Hex output would not match.
        return base64_encode(hash($version->hashAlgorithm(), $privateKey . $data . $privateKey, true));
    }

    /**
     * Empty data, signature or key never verifies.
     */
    public static function verify(string $data, string $signature, string $privateKey, ApiVersion $version = ApiVersion::V7): bool
    {
        if ($data === '' || $signature === '' || $privateKey === '') {
            return false;
        }

        return hash_equals(self::sign($data, $privateKey, $version), $signature);
    }
}
