<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Security\AuditMeta;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The redaction policy that guards newly-durable audit metadata.
 *
 * `$meta` was accepted and discarded for the life of this table. Persisting it
 * is a data-loss fix, but it also promotes ~70 callers' payloads from
 * transient to durable-for-90-days-then-archived. These tests pin the policy
 * that stands between those two facts.
 *
 * Every redaction case here is a POSITIVE CONTROL: it asserts the sensitive
 * value is absent from the encoded output, not merely that some transform ran.
 * A test that only checks "a masked value appears" would still pass if the raw
 * value appeared alongside it.
 */
final class AuditMetaTest extends TestCase
{
    // ---------------------------------------------------------------
    // Empty vs. failed — the distinction the shaped return exists for
    // ---------------------------------------------------------------

    public function testEmptyMetaEncodesToNullWithoutFailure(): void
    {
        $result = AuditMeta::encode([]);

        self::assertNull($result['json'], 'empty meta must store NULL, never "[]"');
        self::assertFalse($result['failed'], 'empty meta is not an encoding failure');
    }

    public function testPayloadEntirelyRemovedByPolicyIsNotAFailure(): void
    {
        // Everything here is on the drop list. "Nothing worth keeping" is a
        // successful encode of nothing — it must NOT raise the failure flag,
        // or /system/health would light up on ordinary moderation traffic.
        $result = AuditMeta::encode(['admin_name' => 'Phillip', 'email_hash' => sha1('a@b.co')]);

        self::assertNull($result['json']);
        self::assertFalse($result['failed']);
    }

    public function testUnencodablePayloadFailsWithoutLosingTheDistinction(): void
    {
        // INF is not representable in JSON and fails in both json_encode and
        // WordPress's wp_json_encode (its sanity check only repairs UTF-8).
        $result = AuditMeta::encode(['ratio' => INF]);

        self::assertNull($result['json']);
        self::assertTrue($result['failed'], 'an encode failure must be distinguishable from "no metadata"');
    }

    // ---------------------------------------------------------------
    // Layer 1 — per-key policy
    // ---------------------------------------------------------------

    public function testRateLimiterRawIpIsNeverStoredVerbatim(): void
    {
        // The sharpest case in the survey. wp_bcc_trust_activity already
        // stores ip_address as VARBINARY and masks it on read; an unmasked
        // copy in meta would be a second channel that bypasses that masking
        // entirely — same row, same value, no mask.
        $result = AuditMeta::encode([
            'action'  => 'vote',
            'user_id' => 7,
            'ip'      => '203.0.113.42',
            'count'   => 91,
        ]);

        self::assertIsString($result['json']);
        self::assertStringNotContainsString('203.0.113.42', $result['json']);
        self::assertStringContainsString('203.0.113.***', $result['json']);
        // Non-sensitive context must survive — redaction is not deletion.
        self::assertStringContainsString('"count":91', $result['json']);
    }

    public function testAdminDisplayNameIsDropped(): void
    {
        $result = AuditMeta::encode(['admin_id' => 3, 'admin_name' => 'Phillip', 'target' => 12]);

        self::assertIsString($result['json']);
        self::assertStringNotContainsString('Phillip', $result['json']);
        // admin_id is retained — the name was redundant, not the attribution.
        self::assertStringContainsString('"admin_id":3', $result['json']);
    }

    public function testUnsaltedEmailHashIsDropped(): void
    {
        $hash   = sha1('someone@example.com');
        $result = AuditMeta::encode(['email_hash' => $hash]);

        self::assertNull($result['json']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function truncatedKeys(): array
    {
        // Opaque identifiers only. Free text is NOT in here any more: it is
        // replaced wholesale rather than shortened, because the first N
        // characters of an exception are exactly where the leak lives.
        return [
            'device fingerprint' => ['fingerprint', '20'],
            'server fingerprint' => ['server_fingerprint', '20'],
        ];
    }

    #[DataProvider('truncatedKeys')]
    public function testIdentifyingAndFreeTextKeysAreTruncated(string $key, string $limitAsString): void
    {
        $limit = (int) $limitAsString;
        $long  = str_repeat('x', $limit + 50);

        $result = AuditMeta::encode([$key => $long]);

        self::assertIsString($result['json']);
        self::assertStringNotContainsString($long, $result['json']);

        // Assert on the DECODED value, not the JSON text: the marker's
        // ellipsis is stored escaped (…), so a substring check against
        // the raw JSON would fail even though the behaviour is correct.
        $decoded = json_decode($result['json'], true);
        self::assertIsArray($decoded);
        self::assertStringEndsWith(AuditMeta::TRUNCATION_MARKER, $decoded[$key]);
        self::assertSame($limit, mb_strlen(
            mb_substr($decoded[$key], 0, -mb_strlen(AuditMeta::TRUNCATION_MARKER), 'UTF-8'),
            'UTF-8'
        ), 'the kept prefix must be exactly the configured limit');
    }

    // ---------------------------------------------------------------
    // Layer 2 — value shape, whatever the key is called
    // ---------------------------------------------------------------

    public function testIpInsideAnUnclassifiedStringIsMasked(): void
    {
        // A key-name rule alone would never catch an address embedded in prose.
        $result = AuditMeta::encode([
            'context' => 'Connection refused connecting to 198.51.100.7 during recalc',
        ]);

        self::assertIsString($result['json']);
        self::assertStringNotContainsString('198.51.100.7', $result['json']);
        self::assertStringContainsString('198.51.100.***', $result['json']);
    }

    public function testIpUnderAnUnknownKeyNameIsStillMasked(): void
    {
        // This is the case that survives a future caller inventing a key the
        // policy has never heard of.
        $result = AuditMeta::encode(['some_future_key' => '198.51.100.9']);

        self::assertIsString($result['json']);
        self::assertStringNotContainsString('198.51.100.9', $result['json']);
    }

    /**
     * Every written form of an address, under a key the policy doesn't know.
     * The expected value is the whole result: the kept network part, and the
     * text around the address unchanged.
     *
     * @return array<string, array{string, string}>
     */
    public static function writtenFormsOfAnAddress(): array
    {
        return [
            'IPv6, eight groups'              => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::***'],
            'IPv6, short form'                => ['2001:db8::dead:beef', '2001:db8:0:0::***'],
            'IPv6, short form at the end'     => ['2001:db8:1:2::', '2001:db8:1:2::***'],
            'IPv6, short form, one last part' => ['2001:db8:1:2::9', '2001:db8:1:2::***'],
            'IPv6, capital letters'           => ['2001:DB8::DEAD:BEEF', '2001:db8:0:0::***'],
            'IPv6, link-local'                => ['fe80::1', 'fe80:0:0:0::***'],
            'IPv6, link-local with zone'      => ['fe80::1%eth0', 'fe80:0:0:0::***%eth0'],
            'IPv6, loopback'                  => ['::1', '0:0:0:0::***'],
            'IPv4 inside IPv6'                => ['::ffff:203.0.113.77', '0:0:0:0::***'],
            'IPv4 inside IPv6, long form'     => ['0:0:0:0:0:ffff:203.0.113.77', '0:0:0:0::***'],
            'IPv4 inside IPv6, hex'           => ['::ffff:cb00:714d', '0:0:0:0::***'],
            'IPv4 inside IPv6, NAT64'         => ['64:ff9b::203.0.113.77', '64:ff9b:0:0::***'],
            'IPv6 in brackets'                => ['[2001:db8::7]', '[2001:db8:0:0::***]'],
            'IPv6 in brackets with port'      => ['[2001:db8::7]:443', '[2001:db8:0:0::***]:443'],
            'IPv6 in a web address'           => ['https://[2001:db8::7]:8443/x', 'https://[2001:db8:0:0::***]:8443/x'],
            'eight groups and a port'         => ['2001:db8:1:2:3:4:5:6:443', '2001:db8:1:2::***'],
            'IPv6 with a prefix length'       => ['2001:db8::7/128', '2001:db8:0:0::***/128'],
            'IPv6 at the end of a sentence'   => ['refused by 2001:db8::7.', 'refused by 2001:db8:0:0::***.'],
            'IPv6 before a colon'             => ['from 2001:db8::7: refused', 'from 2001:db8:0:0::***: refused'],
            'IPv6 after a label'              => ['ip:2001:db8::7', 'ip:2001:db8:0:0::***'],
            'IPv6 after a label ending in d'  => ['id:2001:db8::7', 'id:2001:db8:0:0::***'],
            'IPv6 joined with underscores'    => ['limit_2001:db8::7_60', 'limit_2001:db8:0:0::***_60'],
            'two IPv6 addresses'              => ['2001:db8::7,2001:db8:9::8', '2001:db8:0:0::***,2001:db8:9:0::***'],
            'IPv6 followed by letters'        => ['2001:db8::7ms', '2001:db8:0:0::***ms'],
            'eight groups after a word'       => ['ip2001:db8:1:2:aaaa:bbbb:cccc:dddd', 'ip2001:db8:1:2::***'],
            'eight groups after a hex word'   => ['a::2001:db8:1:2:aaaa:bbbb:cccc:dddd', 'a:0:2001:db8::***'],
            'eight groups after a label'      => ['id:2001:db8:1:2:aaaa:bbbb:cccc:dddd', 'id:2001:db8:1:2::***'],
            'eight groups after a number'     => ['7:2001:db8:1:2:aaaa:bbbb:cccc:dddd', '7:2001:db8:1::***'],
            'IPv4 tail after a number'        => ['7:2001:db8:1:2:3:4:203.0.113.77', '7:2001:db8:1::***'],
            'IPv6 after dots'                 => ['...2001:db8::7', '...2001:db8:0:0::***'],
            'the longest written form'        => ['2001:0db8:1111:2222:3333:4444:255.255.255.255', '2001:db8:1111:2222::***'],
            'IPv4 with a port'                => ['203.0.113.77:443', '203.0.113.***:443'],
            'IPv4 in brackets with port'      => ['[203.0.113.77]:443', '[203.0.113.***]:443'],
            'short IPv6 after a hex word'     => ['a::2001:db8::aaaa:bbbb', 'a:0:0:0::***'],
            'eight groups after a time'       => ['12:30:45:2001:db8:0:1:aaaa:bbbb:cccc:dddd', '12:30:45:2001::***'],
            'IPv4 followed by letters'        => ['203.0.113.77ms', '203.0.113.***ms'],
            'IPv4 joined with underscores'    => ['limit_203.0.113.77_60', 'limit_203.0.113.***_60'],
            'both kinds in one text'          => ['203.0.113.77 and 2001:db8::7', '203.0.113.*** and 2001:db8:0:0::***'],
        ];
    }

    #[DataProvider('writtenFormsOfAnAddress')]
    public function testEveryWrittenFormOfAnAddressIsMasked(string $input, string $expected): void
    {
        self::assertSame($expected, AuditMeta::redact(['value' => $input])['value']);

        // The same inside a list.
        self::assertSame(['list' => [$expected]], AuditMeta::redact(['list' => [$input]]));
    }

    /**
     * Text that only looks like an address, or like a device print.
     *
     * @return array<string, array{string}>
     */
    public static function textThatStays(): array
    {
        return [
            'a time'                   => ['12:30:45'],
            'a date with time'         => ['2026-12-25T12:30:45+00:00'],
            'a time in a sentence'     => ['next run at 12:30:45, then 13:00:00.'],
            'a hardware address'       => ['00:1a:2b:3c:4d:5e'],
            'a PHP method'             => ['AuditLogger::add'],
            'a PHP method, hex name'   => ['Feed::add'],
            'a short PHP class'        => ['DB::prepare'],
            'a class name with digits' => ['Web3::call'],
            'a method after a number'  => ['Step2::add'],
            'a long build number'      => ['8.3.30.1234'],
            'a selector'               => ['p::before'],
            'a ratio'                  => ['3:2:1'],
            'numbers with colons'      => ['155:1:0'],
            'only colons'              => ['a :: b ::: c'],
            'a version'                => ['v1.2.3.4'],
            'a version with 256'       => ['8.3.30.256'],
            'a Cosmos address'         => ['cosmosvaloper1c4k24jzduc365kywrsvf5ujz4ya6mwympnc4en'],
            'an Ethereum address'      => ['0x06012c8cf97BEaD5deAe237070F9587f8E7A266d'],
            'an Ethereum transaction'  => ['0x' . str_repeat('ab12', 16)],
            'a Cosmos transaction'     => [str_repeat('AB12', 16)],
            'a Solana address'         => ['8Db41NmU1i3gSPq6AZWK1tsndJPPTLRP22LDGAz8CHxD'],
            'an asset id'              => ['eip155:1/erc721:0x06012c8cf97BEaD5deAe237070F9587f8E7A266d'],
            'a shorter hash'           => ['ab12ab12ab12ab12'],
            'a longer hash'            => [str_repeat('ab12', 32)],
            'a run id'                 => ['pr5b-0123456789abcdef0123456789abcdef'],
        ];
    }

    #[DataProvider('textThatStays')]
    public function testTextThatOnlyLooksLikeAnAddressStays(string $text): void
    {
        self::assertSame($text, AuditMeta::redact(['value' => $text])['value']);
    }

    public function testADevicePrintIsShortenedUnderAnyKey(): void
    {
        $print = hash('sha256', 'a device');
        $short = substr($print, 0, 20) . AuditMeta::TRUNCATION_MARKER;

        self::assertSame(
            ['type' => 'fingerprint', 'value' => $short, 'list' => [$short], 'text' => "print {$short} added", 'fp' => "fp_{$short}"],
            AuditMeta::redact(['type' => 'fingerprint', 'value' => $print, 'list' => [$print], 'text' => "print {$print} added", 'fp' => "fp_{$print}"])
        );
        // The same length as under its own key.
        self::assertSame($short, AuditMeta::redact(['fingerprint' => $print])['fingerprint']);
    }

    /**
     * On some chains an account is written as 64 hex characters too. Under a
     * key that names something on a chain it stays whole.
     */
    public function testAnIdentifierOnAChainStaysWholeUnderItsKey(): void
    {
        $account = str_repeat('ab12', 16);

        foreach (['contract', 'contract_address', 'canonical_identifier', 'collection', 'mint', 'identifier', 'before', 'after', 'Contract'] as $key) {
            self::assertSame($account, AuditMeta::redact([$key => $account])[$key], $key);
        }

        // Only the hash rule is off there; an address of a computer is not.
        self::assertSame('2001:db8:0:0::***', AuditMeta::redact(['after' => '2001:db8::7'])['after']);
    }

    public function testEmailLiteralIsMaskedAnywhere(): void
    {
        $result = AuditMeta::encode(['context' => 'reported by victim@example.org today']);

        self::assertIsString($result['json']);
        self::assertStringNotContainsString('victim@example.org', $result['json']);
        self::assertStringContainsString('v***@example.org', $result['json']);
    }

    // ---------------------------------------------------------------
    // Free text is REPLACED, not shortened
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function freeTextKeys(): array
    {
        return [
            'raw exception (CronService)' => ['last_error'],
            'generic error'               => ['error'],
            'moderation note'             => ['moderation_note'],
            'operator notes'              => ['notes'],
            'report body'                 => ['report_text'],
            'raw sql'                     => ['query'],
        ];
    }

    #[DataProvider('freeTextKeys')]
    public function testFreeTextContentIsReplacedNotTruncated(string $key): void
    {
        // A realistic exception: the damage is in the FIRST characters, which
        // is exactly what a truncating policy would have kept.
        $text = 'SQLSTATE[42S02]: Base table not found: SELECT secret_col FROM wp_bcc_trust_votes '
              . 'WHERE token = "hunter2" in /var/www/html/wp-content/plugins/bcc-trust/app/Repo.php:412';

        $result = AuditMeta::encode([$key => $text]);
        self::assertIsString($result['json']);

        $decoded = json_decode($result['json'], true);
        self::assertIsArray($decoded[$key], "`{$key}` must become a structured descriptor, not a string");

        // No fragment of the original survives.
        foreach (['SQLSTATE', 'SELECT', 'wp_bcc_trust_votes', 'hunter2', '/var/www/', 'Repo.php', 'secret_col'] as $fragment) {
            self::assertStringNotContainsString($fragment, $result['json'], "`{$fragment}` must not survive");
        }

        // What is kept is only shape — and ONLY shape.
        self::assertSame(['omitted', 'len'], array_keys($decoded[$key]), 'no third field may creep in');
        self::assertSame('free_text', $decoded[$key]['omitted']);
        self::assertSame(mb_strlen($text, 'UTF-8'), $decoded[$key]['len']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function guessableFreeText(): array
    {
        return [
            'moderation note' => ['Suspended after repeated harassment reports'],
            'common db error' => ['Deadlock found when trying to get lock'],
            'short sentence'  => ['spam'],
        ];
    }

    /**
     * No fingerprint of the omitted text may survive — not truncated, not
     * salted-by-nothing, not in any encoding.
     *
     * A hash of guessable prose is a CONFIRMATION ORACLE: someone holding a
     * suspected sentence can hash it and check whether that exact sentence was
     * recorded. Moderation notes are exactly that — a small, highly guessable
     * message space, retained 90 days and archived after. It is the same
     * defect this class already rejects in `email_hash`.
     */
    #[DataProvider('guessableFreeText')]
    public function testNoFingerprintOfOmittedTextIsRetained(string $text): void
    {
        $result = AuditMeta::encode(['moderation_note' => $text]);
        self::assertIsString($result['json']);

        // Try to confirm the guess the way an attacker would.
        $full = hash('sha256', $text);
        foreach ([$full, substr($full, 0, 12), substr($full, 0, 8), md5($text), sha1($text), crc32($text)] as $candidate) {
            self::assertStringNotContainsString(
                (string) $candidate,
                $result['json'],
                'a guessed sentence must not be confirmable from the stored row'
            );
        }
    }

    public function testIdenticalAndDifferentFreeTextAreIndistinguishableOnceOmitted(): void
    {
        // The flip side, stated as an intentional LOSS rather than a bug:
        // two different errors of the same length are now indistinguishable.
        // Correlating recurring failures is a caller concern — it belongs in a
        // bounded error_code, not a hash of the raw message.
        $a = AuditMeta::encode(['last_error' => 'Deadlock found when trying to get lockX']);
        $b = AuditMeta::encode(['last_error' => 'Lost connection to MySQL serverXXXXXXXX']);

        self::assertSame(39, mb_strlen('Deadlock found when trying to get lockX', 'UTF-8'));
        self::assertSame($a['json'], $b['json'], 'equal-length free text must be indistinguishable once omitted');
    }

    public function testACallerSuppliedErrorCodeIsTheSupportedCorrelationRoute(): void
    {
        // The replacement the review asked for: a bounded, structured value
        // chosen at the caller survives intact and IS reviewable.
        $result = AuditMeta::encode([
            'error_code'      => 'DB_DEADLOCK',
            'exception_class' => 'RuntimeException',
            'last_error'      => 'Deadlock found when trying to get lock; SELECT * FROM wp_bcc_trust_votes',
        ]);

        self::assertIsString($result['json']);
        self::assertStringContainsString('DB_DEADLOCK', $result['json']);
        self::assertStringContainsString('RuntimeException', $result['json']);
        self::assertStringNotContainsString('SELECT', $result['json']);
        self::assertStringNotContainsString('wp_bcc_trust_votes', $result['json']);
    }

    // ---------------------------------------------------------------
    // Credential shapes, under any key
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{string, string}>
     */
    public static function credentialShapes(): array
    {
        return [
            'password assignment' => ['db connect failed: password=s3cr3tP@ss host=db1', 's3cr3tP@ss'],
            'api key colon'       => ['api_key: AKIAIOSFODNN7EXAMPLE', 'AKIAIOSFODNN7EXAMPLE'],
            'bearer token'        => ['Authorization Bearer eyJhbGciOiJIUzI1NiJ9.abc123', 'eyJhbGciOiJIUzI1NiJ9.abc123'],
            'url userinfo'        => ['mysql://root:tr0ub4dor@10.0.0.5:3306/bcc', 'tr0ub4dor'],
            'client secret arrow' => ['client_secret => zzz9999secretvalue', 'zzz9999secretvalue'],
        ];
    }

    #[DataProvider('credentialShapes')]
    public function testCredentialShapedValuesAreStrippedUnderAnyKey(string $input, string $secret): void
    {
        // Under a key nobody classified — the net for a secret that turns up
        // somewhere the policy never anticipated.
        $result = AuditMeta::encode(['diagnostic' => $input]);

        self::assertIsString($result['json']);
        self::assertStringNotContainsString($secret, $result['json']);
    }

    public function testCredentialScrubbingDoesNotEatOrdinaryContext(): void
    {
        // A false positive corrupts legitimate audit context, so the rule is
        // deliberately shape-bound rather than keyword-bound.
        $result = AuditMeta::encode([
            'summary' => 'token bucket refilled; auth succeeded; secret santa group renamed',
        ]);

        self::assertIsString($result['json']);
        self::assertStringContainsString('token bucket refilled', $result['json']);
        self::assertStringContainsString('secret santa group renamed', $result['json']);
    }

    public function testVersionNumbersAreNotMistakenForIpAddresses(): void
    {
        // 8.3.30.256 has an out-of-range final octet, so it is not an address
        // and must survive intact. Over-eager masking would corrupt ordinary
        // operational context.
        $result = AuditMeta::encode(['build' => '8.3.30.256']);

        self::assertIsString($result['json']);
        self::assertStringContainsString('8.3.30.256', $result['json']);
    }

    // ---------------------------------------------------------------
    // Layer 3 — structural caps
    // ---------------------------------------------------------------

    public function testUnboundedArraysAreCappedWithAnExplicitCount(): void
    {
        // FraudDetector passes voter_ids with no ceiling.
        $ids    = range(1, AuditMeta::MAX_ARRAY_ELEMENTS + 40);
        $result = AuditMeta::encode(['voter_ids' => $ids]);

        self::assertIsString($result['json']);
        self::assertStringContainsString('_elements_omitted', $result['json'], 'omission must be stated, never silent');
    }

    public function testDeepNestingIsCapped(): void
    {
        $deep = ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => 'too far']]]]]];

        $result = AuditMeta::encode($deep);

        self::assertIsString($result['json']);
        self::assertStringNotContainsString('too far', $result['json']);
        self::assertStringContainsString('_depth_capped', $result['json']);
    }

    public function testOversizePayloadStaysValidJson(): void
    {
        // Cutting a JSON string to fit would emit something no reader can
        // parse. The whole payload is replaced by a well-formed marker object
        // instead, so the row remains machine-readable.
        $result = AuditMeta::encode(['blob' => str_repeat('abcdefghij', 1200), 'other' => 'x']);

        self::assertIsString($result['json']);
        self::assertLessThanOrEqual(AuditMeta::MAX_ENCODED_BYTES, strlen($result['json']));
        self::assertNotNull(json_decode($result['json'], true), 'stored meta must always parse');
    }

    public function testObjectsAreRecordedAsTypeMarkersNotSerialised(): void
    {
        $result = AuditMeta::encode(['thing' => new \stdClass()]);

        self::assertIsString($result['json']);
        self::assertStringContainsString(AuditMeta::REDACTED_MARKER, $result['json']);
        self::assertStringContainsString('object', $result['json']);
    }

    public function testTruncationNeverProducesUnencodableUtf8(): void
    {
        // A cut through the middle of a multi-byte sequence would make the
        // whole encode fail and cost the entire payload, turning a cosmetic
        // limit into data loss.
        $result = AuditMeta::encode(['context' => str_repeat('é', 400)]);

        self::assertIsString($result['json']);
        self::assertFalse($result['failed']);
        self::assertNotNull(json_decode($result['json'], true));
    }

    public function testOrdinaryMetadataSurvivesIntact(): void
    {
        // The policy must not be so aggressive that it defeats the point of
        // recording metadata at all.
        $result = AuditMeta::encode([
            'chain_slug'    => 'solana',
            'collection_id' => 100,
            'before'        => null,
            'after'         => '8Db41NmU1i3gSPq6AZWK1tsndJPPTLRP22LDGAz8CHxD',
            'dry_run'       => false,
        ]);

        self::assertIsString($result['json']);
        $decoded = json_decode($result['json'], true);

        self::assertSame('solana', $decoded['chain_slug']);
        self::assertSame(100, $decoded['collection_id']);
        self::assertNull($decoded['before']);
        self::assertSame('8Db41NmU1i3gSPq6AZWK1tsndJPPTLRP22LDGAz8CHxD', $decoded['after']);
        self::assertFalse($decoded['dry_run']);
    }
}
