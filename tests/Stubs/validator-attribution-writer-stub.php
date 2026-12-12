<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Trust\Onchain\Services\PagePowerContext;

/** Subprocess-only attribution adapter for the real ActivityStreamWriter. */
final class ValidatorContentAttributionRepository
{
    public static bool $unavailable = false;
    /** @var list<array{post_id:int,actor:int,owner:int|null,writes:array<mixed>,activities:array<mixed>}> */
    public static array $calls = [];

    public static function store(int $postId, PagePowerContext $context): void
    {
        self::$calls[] = ['post_id' => $postId, 'actor' => $context->actorId, 'owner' => $context->ownerUserId,
            'writes' => $GLOBALS['__bcc_pin']['writes'], 'activities' => $GLOBALS['__bcc_pin']['activities'] ?? []];
        if (self::$unavailable) {
            throw new \RuntimeException('Injected attribution failure.');
        }
    }
}
