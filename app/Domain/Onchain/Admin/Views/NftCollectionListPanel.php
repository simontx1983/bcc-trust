<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Admin\Views;

use BCC\Trust\Onchain\Admin\NftCollectionListIntake as Intake;
use BCC\Trust\Onchain\Admin\NftDiscoveryPage;
use BCC\Trust\Onchain\Admin\VerifyCollectionsPage;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Support\CollectionListRun as Run;
use BCC\Trust\Onchain\Support\ExplorerLinkBuilder;
use BCC\Trust\Onchain\ValueObjects\CollectionMetadataRules;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Add several collections" on NFT Discovery: the box, the progress line and
 * the table to compare and tick.
 *
 * Drawing it asks no provider and writes nothing.
 *
 * ── PICTURES ────────────────────────────────────────────────────────────
 * The picture address of a collection is chosen by whoever made it, so a
 * strange host must not learn who opened this page (F-117). No picture is in
 * the HTML as a `src`; the script adds it, and only
 *
 *   - for our own IPFS gateway and {@see PICTURE_HOSTS}, once the line is on
 *     screen;
 *   - for every other host, after the administrator presses the button.
 *
 * @phpstan-import-type ListLine from Run
 */
final class NftCollectionListPanel
{
    /**
     * Picture services we already use for the lookup itself, by exact host.
     *
     * `i.seadn.io` serves the copy that Alchemy's collection data points to.
     * A collection's maker can pick a picture there, but can't see who loads it.
     */
    private const PICTURE_HOSTS = ['i.seadn.io'];

    /** @var array<string, array{0: string, 1: string}> tone and words per state */
    private const RESULTS = [
        Run::WAITING         => ['', 'Not checked yet'],
        Run::ASKING          => ['warn', 'No answer. This says nothing about the collection.'],
        Run::READY           => ['ok', 'Ready'],
        Run::NEEDS_NAME      => ['warn', 'Needs a name'],
        Run::EXISTS          => ['', 'Already on the site'],
        Run::HIDDEN          => ['', 'Hidden by staff'],
        Run::TWICE           => ['', 'Twice in your list'],
        Run::UNKNOWN_CHAIN   => ['bad', 'We don’t know this chain'],
        Run::CHAIN_OFF       => ['bad', 'This chain can’t take collections yet'],
        Run::BAD_ADDRESS     => ['bad', 'This address isn’t valid for this chain'],
        Run::OTHER_CHAIN     => ['bad', 'This address belongs to another chain'],
        Run::NOT_NFT         => ['bad', 'This isn’t an NFT collection'],
        Run::NOT_DECLARED    => ['bad', 'This contract doesn’t say it is an NFT collection'],
        Run::UNSUPPORTED     => ['', 'This kind of NFT isn’t supported yet'],
        Run::COLLISION       => ['bad', 'Another collection is stored under almost the same address'],
        Run::NO_ANSWER       => ['warn', 'No answer. This says nothing about the collection.'],
        Run::NO_ANSWER_CHAIN => ['warn', 'No answer. Is the chain right?'],
        Run::NO_CONTRACT     => ['warn', 'No contract found at this address'],
        Run::NOT_CHECKED     => ['', 'Not checked yet'],
        Run::SAVE_FAILED     => ['warn', 'Couldn’t save this one. Try again.'],
        Run::CHANGED         => ['warn', 'Changed since you looked. Check again.'],
        Run::CHOSEN          => ['', 'Waiting'],
        Run::CREATING        => ['warn', 'Couldn’t create the community. Try again.'],
        Run::CREATED         => ['ok', 'Community created'],
        Run::CREATE_FAILED   => ['warn', 'Couldn’t create the community. Try again.'],
        Run::PENDING         => ['warn', 'Community creation is already running.'],
    ];

    /** @var array<string, array{0: string, 1: string}> */
    private const NOTICES = [
        Intake::EMPTY_LIST  => ['warning', 'Paste at least one line.'],
        Intake::TOO_MANY    => ['warning', 'This list has more than 50 lines. Nothing was checked.'],
        Intake::UNFINISHED  => ['warning', 'You have an unfinished list.'],
        Intake::GONE        => ['warning', 'This list is no longer available. Paste it again.'],
        Intake::BUSY        => ['info', 'The last line is still in progress. Wait a moment, then press Continue.'],
        Intake::NOT_SAVED   => ['error', 'Couldn’t save the list. Try again.'],
        Intake::NONE_TICKED => ['warning', 'Tick at least one collection.'],
    ];

    /** @param string $result the redirect's result code, untrusted */
    public static function render(string $family, string $result): void
    {
        $run = Run::load(get_current_user_id());

        wp_enqueue_script(
            'bcc-nft-collection-list',
            BCC_TRUST_URL . 'assets/js/nft-collection-list.js',
            [],
            (string) (@filemtime(BCC_TRUST_PATH . 'assets/js/nft-collection-list.js') ?: BCC_TRUST_VERSION),
            true
        );
        ?>
        <section id="bcc-nftd-list" class="bcc-panel bcc-intake-panel" aria-labelledby="bcc-nftd-list-title">
            <h2 id="bcc-nftd-list-title">Add several collections</h2>
            <?php
            if (isset(self::NOTICES[$result])) {
                [$type, $message] = self::NOTICES[$result];
                echo '<div class="notice inline notice-' . esc_attr($type) . '"><p>' . esc_html($message) . '</p></div>';
            }

            if ($run !== null) {
                self::render_run($run, $family, $result === Intake::NEXT);
            }
            if ($run === null || $run->isSettled()) {
                self::render_box($family);
            }
            ?>
        </section>
        <?php
    }

    private static function render_box(string $family): void
    {
        $names = [];
        foreach (ChainRepository::getActive() as $chain) {
            if (NftDiscoveryPage::takesCollections($chain)) {
                $names[] = (string) $chain->name;
            }
        }

        if ($names === []) {
            echo '<p>No chain can take collections yet. Set this per chain under Chain settings and capabilities.</p>';
            return;
        }
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-bcc-run>
            <input type="hidden" name="action" value="<?php echo esc_attr(Intake::ACTION_START); ?>">
            <input type="hidden" name="family" value="<?php echo esc_attr($family); ?>">
            <?php wp_nonce_field(Intake::ACTION_START, '_wpnonce', false); ?>
            <p><label for="bcc-nftd-list-text">One per line: the chain, then the contract address. Up to <?php echo (int) Run::MAX_LINES; ?> lines.</label></p>
            <textarea id="bcc-nftd-list-text" name="bcc_nftd_list" class="large-text bcc-mono" rows="8" required
                      spellcheck="false" autocomplete="off" aria-describedby="bcc-nftd-list-chains"></textarea>
            <p id="bcc-nftd-list-chains" class="description">Chains you can use: <?php echo esc_html(implode(', ', $names)); ?></p>
            <p><button type="submit" class="button button-primary">Check these collections</button></p>
        </form>
        <?php
    }

    private static function render_run(Run $run, string $family, bool $continues): void
    {
        $next  = $run->next();
        $lines = $run->lines();
        $idle  = $next === null;
        ?>
        <div class="notice inline notice-info"><p>
            A passed check means it is an NFT contract. It does not mean it is the official one.
            Compare each contract with the project’s own site.
        </p></div>
        <?php
        if ($next !== null) {
            self::render_progress($run, $next, $family, $continues);
        }

        $counts = array_count_values(array_column($lines, 'state'));
        $ticked = 0;
        $waitingPictures = false;
        $pictures = [];
        foreach ($lines as $index => $line) {
            $ticked += $run->startsTicked($index) ? 1 : 0;
            // While lines are being worked on the page reloads every few
            // seconds, so pictures wait until the table can be compared.
            $pictures[$index] = $idle ? self::picture($line['seen']['image'] ?? null) : null;
            $waitingPictures  = $waitingPictures || ($pictures[$index]['when'] ?? '') === 'press';
        }
        $canCreate = $idle && ($counts[Run::READY] ?? 0) + ($counts[Run::NEEDS_NAME] ?? 0) > 0;
        ?>
        <div class="bcc-nftd-list__bar">
            <p><?php echo esc_html(self::summary($counts, count($lines))); ?></p>
            <?php if ($waitingPictures): ?>
                <div id="bcc-nftd-pictures" class="bcc-nftd-list__pictures" hidden>
                    <button type="button" class="button" aria-describedby="bcc-nftd-pictures-note">Show the other pictures</button>
                    <p id="bcc-nftd-pictures-note" class="description">Your browser loads them from outside websites.</p>
                </div>
            <?php endif; ?>
        </div>

        <table class="widefat striped bcc-nftd-list__table">
            <thead><tr>
                <th scope="col"><span class="screen-reader-text">Create</span></th>
                <th scope="col">Picture</th>
                <th scope="col">Name</th>
                <th scope="col">Pieces</th>
                <th scope="col">Chain</th>
                <th scope="col">Contract</th>
                <th scope="col">Result</th>
            </tr></thead>
            <tbody>
            <?php foreach ($lines as $index => $line) {
                self::render_line($run, $index, $line, $pictures[$index], $family, $idle);
            } ?>
            </tbody>
        </table>

        <p class="description">Lines you leave out stay unverified in
            <a href="<?php echo esc_url(add_query_arg(['page' => VerifyCollectionsPage::PAGE_SLUG], admin_url('admin.php'))); ?>">Verify Collections</a>.
            You can remove them there.</p>

        <?php if ($canCreate): ?>
            <form id="bcc-nftd-confirm" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-bcc-run>
                <?php self::hidden(Intake::ACTION_CONFIRM, $run->id(), $family, Intake::confirmNonce($run->id())); ?>
                <p><strong>Are these the official contracts?</strong></p>
                <p><button type="submit" class="button button-primary" data-one="Create 1 community" data-many="Create %d communities"><?php
                    echo esc_html(self::createLabel($ticked));
                ?></button></p>
            </form>
        <?php endif; ?>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php self::hidden(Intake::ACTION_DISCARD, $run->id(), $family, Intake::discardNonce($run->id())); ?>
            <p><button type="submit" class="button-link">Discard this list</button></p>
        </form>
        <?php
    }

    private static function render_progress(Run $run, int $next, string $family, bool $continues): void
    {
        $lines    = $run->lines();
        $creating = $lines[$next]['state'] === Run::CHOSEN;

        if ($creating) {
            $picked = array_filter($lines, static fn (array $line): bool => $line['picked']);
            $left   = array_filter($picked, static fn (array $line): bool => $line['state'] === Run::CHOSEN);
            $text   = sprintf('Creating community %d of %d.', count($picked) - count($left) + 1, count($picked));
        } else {
            $text = sprintf('Checking line %d of %d.', $next + 1, count($lines));
        }
        ?>
        <form id="bcc-nftd-step" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
              class="bcc-nftd-list__progress" data-bcc-run <?php echo $continues ? 'data-bcc-next' : ''; ?>>
            <?php self::hidden(Intake::ACTION_STEP, $run->id(), $family, Intake::stepNonce($run->id(), $next)); ?>
            <input type="hidden" name="line" value="<?php echo (int) $next; ?>">
            <p id="bcc-nftd-running" role="status" hidden><?php echo esc_html($text . ' Keep this page open.'); ?></p>
            <p id="bcc-nftd-paused">You have an unfinished list.</p>
            <button type="button" id="bcc-nftd-stop" class="button" hidden>Stop</button>
            <button type="submit" id="bcc-nftd-continue" class="button button-primary">Continue</button>
        </form>
        <?php
    }

    /**
     * @param ListLine $line
     * @param array{url: string, link: string, when: string, referrer: string}|null $picture
     */
    private static function render_line(Run $run, int $index, array $line, ?array $picture, string $family, bool $idle): void
    {
        $state     = $line['state'];
        $twin      = $state === Run::READY && $run->hasTwinName($index);
        $name      = trim((string) ($line['seen']['name'] ?? ''));
        $pieces    = $line['seen']['pieces'] ?? null;
        $shown     = $name !== '' ? $name : $line['typed'];
        $canTick   = $idle && ($state === Run::READY || $state === Run::NEEDS_NAME);
        $label     = $name !== '' ? $name : $line['contract'];
        $chain     = $line['chain'] > 0 ? ChainRepository::getById($line['chain']) : null;
        $lookUp    = $line['seen'] !== null && $chain !== null
            ? ExplorerLinkBuilder::addressUrl($chain->explorer_url, $line['contract'])
            : null;
        [$tone, $words] = self::RESULTS[$state] ?? ['', 'Not checked yet'];
        $retry = $idle && in_array($state, [...Run::RETRY_LOOKUP, ...Run::RETRY_CREATE, Run::ASKING, Run::CREATING], true);
        ?>
        <tr>
            <td class="bcc-nftd-list__tick"><?php if ($canTick): ?>
                <input type="checkbox" form="bcc-nftd-confirm" name="lines[<?php echo (int) $index; ?>]"
                       value="<?php echo esc_attr($run->mark($index)); ?>"
                       aria-label="<?php echo esc_attr('Create a community for ' . $label); ?>"
                       <?php echo $run->startsTicked($index) ? 'checked' : ''; ?>>
            <?php endif; ?></td>
            <td data-label="Picture"<?php self::none($line['seen'] === null || !$idle); ?>><?php self::render_picture($picture, $line['seen'] !== null && $idle); ?></td>
            <td data-label="Name"<?php self::none($shown === '' && !$canTick); ?>><?php if ($canTick && $state === Run::NEEDS_NAME): ?>
                <input type="text" form="bcc-nftd-confirm" name="names[<?php echo (int) $index; ?>]"
                       maxlength="<?php echo (int) CollectionMetadataRules::MAX_NAME; ?>"
                       placeholder="Collection name" aria-label="<?php echo esc_attr('Collection name for ' . $line['contract']); ?>">
            <?php else: echo esc_html($shown !== '' ? $shown : '-'); endif; ?></td>
            <td data-label="Pieces"<?php self::none($line['seen'] === null); ?>><?php
                echo esc_html($pieces !== null ? number_format_i18n($pieces) : ($line['seen'] !== null ? 'Not known' : '-'));
            ?></td>
            <td data-label="Chain"<?php self::none($line['chain_name'] === ''); ?>><?php echo esc_html($line['chain_name'] !== '' ? $line['chain_name'] : '-'); ?></td>
            <td data-label="Contract"><code><?php echo esc_html($line['contract']); ?></code>
                <?php if ($lookUp !== null): ?>
                    <a href="<?php echo esc_url($lookUp); ?>" target="_blank" rel="noopener noreferrer"
                       aria-label="<?php echo esc_attr('Look up ' . $label); ?>">Look it up</a>
                <?php endif; ?></td>
            <td data-label="Result"><span class="bcc-nftd-list__result<?php echo $tone !== '' ? ' is-' . esc_attr($tone) : ''; ?>"><?php
                echo esc_html($twin ? 'Ready. Same name as another collection.' : $words);
            ?></span>
            <?php if ($retry): ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-bcc-run>
                    <?php self::hidden(Intake::ACTION_STEP, $run->id(), $family, Intake::stepNonce($run->id(), $index)); ?>
                    <input type="hidden" name="line" value="<?php echo (int) $index; ?>">
                    <button type="submit" class="button button-small" aria-label="<?php echo esc_attr('Try again: ' . $label); ?>">Try again</button>
                </form>
            <?php endif; ?></td>
        </tr>
        <?php
    }

    /** A cell with nothing to say yet: a dash in the table, left out on a phone. */
    private static function none(bool $none): void
    {
        echo $none ? ' class="is-none"' : '';
    }

    /** @param array{url: string, link: string, when: string, referrer: string}|null $picture */
    private static function render_picture(?array $picture, bool $checked): void
    {
        if ($picture === null) {
            echo $checked ? 'None' : '-';
            return;
        }
        ?>
        <img alt="" width="56" height="56" class="bcc-nftd-list__picture" hidden
             data-bcc-src="<?php echo esc_url($picture['url']); ?>" data-when="<?php echo esc_attr($picture['when']); ?>"
             referrerpolicy="<?php echo esc_attr($picture['referrer']); ?>">
        <a href="<?php echo esc_url($picture['link']); ?>" target="_blank" rel="noopener noreferrer"
           referrerpolicy="no-referrer">Open picture</a>
        <?php
    }

    /**
     * How a line's picture may be shown, or null when there is none.
     *
     * @return array{url: string, link: string, when: string, referrer: string}|null
     */
    private static function picture(?string $raw): ?array
    {
        $image = CollectionMetadataRules::presentImage($raw);
        $url   = $image['url'];
        if ($url === null) {
            return null;
        }

        if ($image['fallback_url'] !== null) {
            // Our gateway opens to our own sites by name, so it needs to be told
            // which site asks: the address of the site, never of the page.
            return ['url' => $url, 'link' => $image['fallback_url'], 'when' => 'visible', 'referrer' => 'origin'];
        }

        return [
            'url'      => $url,
            'link'     => $url,
            'when'     => self::isKnownPictureHost($url) ? 'visible' : 'press',
            'referrer' => 'no-referrer',
        ];
    }

    private static function isKnownPictureHost(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && in_array(strtolower((string) ($parts['host'] ?? '')), self::PICTURE_HOSTS, true)
            && !isset($parts['user']) && !isset($parts['port']);
    }

    /** @param array<string, int> $counts */
    private static function summary(array $counts, int $total): string
    {
        $done = 0;
        $parts = [];
        foreach ([
            '%d ready'               => [Run::READY],
            '%d created'             => [Run::CREATED],
            '%d without a name'      => [Run::NEEDS_NAME],
            '%d already on the site' => [Run::EXISTS],
            '%d to try again'        => [...Run::RETRY_LOOKUP, ...Run::RETRY_CREATE, Run::ASKING, Run::CREATING],
            '%d to go'               => [Run::WAITING, Run::CHOSEN],
        ] as $words => $states) {
            $count = array_sum(array_intersect_key($counts, array_flip($states)));
            $done += $count;
            if ($count > 0) {
                $parts[] = sprintf($words, $count);
            }
        }
        if ($total > $done) {
            $parts[] = sprintf('%d not possible', $total - $done);
        }

        return ($total === 1 ? '1 line: ' : $total . ' lines: ') . implode(', ', $parts);
    }

    private static function createLabel(int $count): string
    {
        return $count === 1 ? 'Create 1 community' : sprintf('Create %d communities', $count);
    }

    private static function hidden(string $action, string $listId, string $family, string $nonce): void
    {
        ?>
        <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
        <input type="hidden" name="list" value="<?php echo esc_attr($listId); ?>">
        <input type="hidden" name="family" value="<?php echo esc_attr($family); ?>">
        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr(wp_create_nonce($nonce)); ?>">
        <?php
    }
}
