<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\ValueObjects;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Private continuity record, never an authorization or public identity.
 *
 * @phpstan-type Acquisition array{version:1,state:'current'|'invalidated',owner_user_id:int|null,binding_hash:string,token:string}
 */
final class PageAcquisitionState
{
    public const MAX_BYTES = 512;

    /** @return Acquisition */
    public static function decode(string $raw): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES || preg_match('/[^\x20-\x7e]/', $raw) !== 0) {
            throw new \InvalidArgumentException('Acquisition bytes are not canonical.');
        }
        try {
            $value = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \InvalidArgumentException('Acquisition JSON is unavailable.', 0, $error);
        }
        if (!is_array($value) || array_keys($value) !== ['version', 'state', 'owner_user_id', 'binding_hash', 'token']) {
            throw new \InvalidArgumentException('Acquisition fields are not canonical.');
        }
        $state = $value['state'];
        $owner = $value['owner_user_id'];
        $hash = $value['binding_hash'];
        $token = $value['token'];
        if ($value['version'] !== 1 || ($state !== 'current' && $state !== 'invalidated')
            || ($owner !== null && (!is_int($owner) || $owner <= 0))
            || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1
            || !is_string($token) || preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) {
            throw new \InvalidArgumentException('Acquisition values are not canonical.');
        }
        $record = ['version' => 1, 'state' => $state, 'owner_user_id' => $owner, 'binding_hash' => $hash, 'token' => $token];
        if (self::canonical($record) !== $raw) {
            throw new \InvalidArgumentException('Acquisition serialization is not canonical.');
        }
        return $record;
    }

    /** @param array<string,mixed> $record */
    public static function encode(array $record): string
    {
        $raw = self::canonical($record);
        self::decode($raw);
        return $raw;
    }

    /** @param array<string,mixed> $record */
    private static function canonical(array $record): string
    {
        try {
            $raw = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $error) {
            throw new \InvalidArgumentException('Acquisition cannot be serialized.', 0, $error);
        }
        return $raw;
    }
}
