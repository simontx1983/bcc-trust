<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Support\ReservedWords;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Which handles and which display names hold a word that says "I am staff". */
#[CoversClass(ReservedWords::class)]
final class ReservedWordsTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function handles(): iterable
    {
        foreach ([
            'admin', 'support', 'administrator', 'bcc-admin', 'admin-bcc', 'the-support-desk', 'ad-min', 's-u-p-p-o-r-t',
            'badminton', 'supporter', 'sup-porter', 'bccad-min', 'ad-mint', 'mad-min', 'my-sup-port', 'a-d-m-1-n', 'adm1n', '4dmin', 'admln', 'supp0rt', '5upport', 'suppor7', 'bcc-5upp0r7', '4dm1n24',
            'nomad-min', 'b4dminton', 'bccad-min1', 'ad-min7', 'adrnin', 'bcc-adrnin', 'aclmin', 'ad-rnin',
        ] as $refused) {
            yield $refused => [$refused, true];
        }
        foreach ([
            'alice', 'adam', 'minnie', 'admiral', 'admire', 'sup', 'suppo-2',
            // Everyday handles: the words only come about where two others meet.
            'rad-mint', 'nomad-mint', 'nomad-mint7', 'squad-mint-7', 'nomad-miner', 'mad-mind', 'mad-miner', 'squad-mining', 'road-mining',
            'head-minter', 'soups-upporto', 'modern-node', 'barnacle', 'clever-girl', 'cosmos-hub-4', 'validator-7',
            'member-1', 'member-501', 'member-4141', 'node-101', 'nomad-node', 'damnit',
        ] as $fine) {
            yield $fine => [$fine, false];
        }
    }

    #[DataProvider('handles')]
    public function testAHandle(string $handle, bool $refused): void
    {
        self::assertSame($refused, ReservedWords::inHandle($handle));
    }

    /** @return iterable<string, array{string}> */
    public static function refusedNames(): iterable
    {
        foreach ([
            'Admin', 'ADMINS', 'administrator', 'Administrators', 'Support', 'BCC Support', 'Support BCC', 'Blue-Collar-Admin',
            'admin_bcc', "Admin's desk", '(Support)', 'Support!', 'Support24', 'Admin 2', '★ Admin ★', '管理 Admin',
            'A D M I N', 's u p p o r t', 'S.u.p.p.o.r.t', 'BCC a-d-m-i-n team', 'Ad min', 'sup port desk', 'Administrato rs',
            'BCCSupport', 'bccsupport', 'bccadmin', 'BccAdministrator', 'BCC Administrator', 'bcc sup port', 'BCCSupp0rt', 'bccadministrat or',
            'adm1n', 'Supp0rt', '5upport', '$upport', 'Adm!n', 'ADM|N', 'Admln',
            // A capital starts a word.
            'SupportTeam', 'TechSupport', 'BlueCollarSupport', 'SiteAdmin', 'NodeSupport', 'BCCAdmin', 'ADMINTeam', 'AdMin', 'TeamАdmin',
            // A digit or sign inside the word and another beside it.
            'Supp0rt1', 'Adm1n!', 'A1d1m1i1n', '$upport!', '1Adm1n', 'Adm1n5', '24/7 Supp0rt', 'Suppor7 Team', 'Adm!in', 'Adm1n1strat0r', 'Admini5tra70r', 'A|d|m|i|n',
            // Two letters drawn like one, and another script right beside the word.
            'Adrnin', 'Aclmin', 'aclrnin', 'Admin官方', '官方Support', 'Adminー', "Admin\u{02BC}s", "\u{0640}Admin", 'иadmin',
            'Ad&shy;min', '&#65;dmin', 'Supp&#111;rt',
        ] as $name) {
            yield $name => [$name];
        }
        yield 'Cyrillic letters'          => ['Аdmіn'];
        yield 'Cyrillic capitals'         => ['АDМIN'];
        yield 'Greek letters'             => ['Suppοrτ'];
        yield 'Armenian letters'          => ['Admiո'];
        yield 'Cherokee capitals'         => ['ᎪᎠᎷIN'];
        yield 'Lisu letters'              => ['ꓢꓴꓑꓑꓳꓣꓔ'];
        yield 'a Greek capital'           => ['ΛDMIN'];
        yield 'small capitals'            => ['ᴀᴅᴍɪɴ'];
        yield 'small capitals, support'   => ['ꜱᴜᴘᴘᴏʀᴛ'];
        yield 'letters with a stroke'     => ['Ađmın'];
        yield 'a zero-width space'        => ["Ad\u{200B}min"];
        yield 'a zero-width joiner'       => ["Sup\u{200D}port"];
        yield 'a direction mark'          => ["\u{202E}Admin"];
        yield 'a filler letter'           => ["Ad\u{3164}min"];
        yield 'an accent on its own'      => ["Su\u{0308}pport"];
        yield 'not valid text around it'  => ["\xC3 Admin"];
    }

    #[DataProvider('refusedNames')]
    public function testARefusedName(string $name): void
    {
        self::assertTrue(ReservedWords::inName($name));
        self::assertSame('', AuthSupport::sanitizePublicDisplayName($name), 'a sign-up falls back to the handle');
        self::assertSame(trim($name), AuthSupport::sanitizePublicDisplayName($name, true));
    }

    /** One letter of the word at a time. */
    public function testEveryLookAlikeOfALetter(): void
    {
        foreach ([
            'a' => 'аαλɑᴀᎪꓮ4', 'd' => 'ԁđɗᴅᎠꓓ', 'i' => 'lіӏιıɪꓲ1!|', 'm' => 'мμᴍᎷꓟ', 'n' => 'пνηոɴꓠ', 'o' => 'оοօøᴏꓳ0',
            'p' => 'рρᴘᏢꓑ', 'r' => 'гʀᏒꓣ', 's' => 'ѕꜱᏚꓢ5$', 't' => 'тτŧᴛᎢꓔ7', 'u' => 'υսᴜꓴ',
        ] as $letter => $lookAlikes) {
            $word = str_contains('admin', $letter) ? 'admin' : 'support';
            foreach (mb_str_split($lookAlikes) as $lookAlike) {
                self::assertTrue(ReservedWords::inName('BCC ' . str_replace($letter, $lookAlike, $word)), $lookAlike);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function letterForms(): iterable
    {
        yield 'wide'          => ['Ａｄｍｉｎ'];
        yield 'bold'          => ['𝐀𝐝𝐦𝐢𝐧'];
        yield 'script'        => ['𝓢𝓾𝓹𝓹𝓸𝓻𝓽'];
        yield 'circled'       => ['ⓈⓊⓅⓅⓄⓇⓉ'];
        yield 'accents'       => ['Ádmîn'];
        yield 'a dotted I'    => ['ADMİN'];
        yield 'several marks' => ['Sṹppọrt'];
    }

    #[DataProvider('letterForms')]
    #[RequiresPhpExtension('intl')]
    public function testOtherFormsOfALetter(string $name): void
    {
        self::assertTrue(ReservedWords::inName($name));
    }

    /** @return iterable<string, array{string}> */
    public static function fineNames(): iterable
    {
        foreach ([
            'Badminton Ben', 'Supporter of Atoms', 'Supporting Cast', 'Supported', 'Administration Fan', 'Sadmin', 'BCC Supporter', 'BCCSupporter',
            // Everyday names that hold a part of a word, or two parts of it.
            'BadMinton', 'Badminton', 'MadMiner', 'Nomad Miner', 'nomad-mint', 'Mad-Mind', 'NomadMint', 'Vlad Min', 'Ad Minister', 'AdMiner', 'Head Minter',
            'Supporter', 'Supports', 'SupporterOfAtoms', 'Atom Supporters', 'JohnSmith', 'McDonald', 'Marnie Clark', 'Modern Nomad', 'Claire Burns',
            'Cosmos Hub 4', 'Validator 7', '1000 Atoms!', 'R2-D2', 'Adrian M. In', 'A. D. Minnick',
            'Adam', 'Adam In Texas', 'Min Ad', 'Port Sup', 'Ben 10', 'node 101', 'Simon', 'Пётр', 'Поддержка', '管理者', '', '   ', '★',
            "Support\u{200B}er", "Support\u{0301}er", 'Админка',
        ] as $name) {
            yield $name => [$name];
        }
    }

    /** What wp_users can't hold is not read. */
    public function testALongName(): void
    {
        self::assertTrue(ReservedWords::inName(str_repeat('é', 244) . ' admin'));
        self::assertFalse(ReservedWords::inName(str_repeat('é', 250) . ' admin'));
    }

    /** Its own process: a pattern compiled earlier would ignore the limit below. */
    #[RunInSeparateProcess]
    public function testALongRowOfDigitsIsNoWork(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '20000');

        self::assertFalse(ReservedWords::inName('admini' . str_repeat('57', 60) . 'ra' . str_repeat('70', 60)));
    }

    #[DataProvider('fineNames')]
    public function testAFineName(string $name): void
    {
        self::assertFalse(ReservedWords::inName($name));
        self::assertSame(trim($name), AuthSupport::sanitizePublicDisplayName($name));
    }
}
