<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Admin;

use BCC\Trust\Onchain\Repositories\SolanaVoteRepository;
use BCC\Trust\Onchain\Services\SolanaIdentityChange;
use BCC\Trust\Onchain\Services\SolanaVoteGate;
use BCC\Trust\Onchain\Services\ValidatorPageFacts;
use BCC\Trust\Onchain\Support\SolanaRowDecision;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Chains ▸ Validators, above the chain list: the Solana validators whose vote
 * account or identity address is an open question. Shown only while there is
 * one. The one button confirms a new identity address; the server checks it
 * ({@see SolanaIdentityChange}).
 *
 * @phpstan-import-type SolanaCase from SolanaVoteRepository
 */
final class SolanaIdentityPanel
{
    public const ACTION = 'bcc_solana_identity_confirm';

    private const LIMIT = 50;

    private const NO_BUTTON = 'There is no button for this yet. Please tell the BCC developers today. The name of the validator is enough.';

    public static function register_actions(): void
    {
        add_action('admin_post_' . self::ACTION, [self::class, 'handle_confirm']);
    }

    public static function handle_confirm(): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();

        $validatorId = isset($_POST['validator_id']) ? (int) $_POST['validator_id'] : 0;
        AdminActionSupport::requireNonce(self::ACTION . '_' . $validatorId);

        $seen = isset($_POST['seen_identity']) && is_string($_POST['seen_identity'])
            ? sanitize_text_field(wp_unslash($_POST['seen_identity']))
            : '';

        $args = ['page' => ChainsPage::PAGE_SLUG, 'subtab' => 'validators'];
        try {
            $args['solana_result'] = $validatorId > 0 && $seen !== ''
                ? SolanaIdentityChange::confirm($validatorId, $seen)
                : 'not_open';
            if ($args['solana_result'] === 'changed') {
                ValidatorPageFacts::bumpGeneration();
            }
        } catch (\Throwable $e) {
            $args['solana_result'] = 'failed';
            $args['ref']           = AdminActionSupport::failure($e, 'admin_solana_identity_change_failed', 'validator', $validatorId);
        }

        AdminActionSupport::redirect($args);
    }

    /** @return array{type: string, message: string}|null */
    public static function noticeFor(string $result, string $ref): ?array
    {
        return match ($result) {
            'changed'       => ['type' => 'success', 'message' => 'Done. The validator has its new identity address. Its page, owner and reviews stayed as they were.'],
            'not_open'      => ['type' => 'info', 'message' => 'Nothing was changed: this case has changed or is no longer open. Please look at the list again.'],
            'not_fresh'     => ['type' => 'warning', 'message' => 'Nothing was changed: the last complete refresh of Solana is too old. Try again after the next one. It runs every 4 hours.'],
            'running'       => ['type' => 'info', 'message' => 'Nothing was changed: the regular refresh is running right now. Try again in a few minutes.'],
            'not_confirmed' => ['type' => 'warning', 'message' => 'Nothing was changed: the two services did not both confirm the new address. Try again later.'],
            'history'       => ['type' => 'warning', 'message' => 'Nothing was changed: the credit history could not be confirmed. Try again tomorrow. If it still says this, please tell the BCC developers. The name of the validator is enough.'],
            'taken'         => ['type' => 'warning', 'message' => 'Nothing was changed: another validator already has this identity address. ' . self::NO_BUTTON],
            'failed'        => ['type' => 'error', 'message' => 'That did not work. Nothing was changed. Reference: ' . $ref],
            default         => null,
        };
    }

    /**
     * What happened, in a few short sentences.
     *
     * @param string|null $formerOf another validator that had the new address before
     */
    public static function explain(?string $kind, ?string $state, ?string $formerOf = null): string
    {
        return match ($kind) {
            SolanaRowDecision::NEW_IDENTITY   => $formerOf !== null
                ? 'It has a new identity address. The vote account is the same. But another validator had this address before: ' . $formerOf . '. So it does not change by itself. Please ask the BCC developers before you use the button.'
                : 'It has a new identity address. The vote account is the same. If two services confirm it, it changes by itself, usually within a day. If it is still here tomorrow, please use the button.',
            SolanaRowDecision::IDENTITY_TAKEN => 'It has a new identity address, but another validator uses that address too. ' . self::NO_BUTTON,
            SolanaRowDecision::OTHER_VOTE     => 'Its identity address now belongs to another vote account. ' . self::NO_BUTTON,
            SolanaRowDecision::NAMES_MANY     => 'Its identity address now belongs to more than one vote account. ' . self::NO_BUTTON,
            SolanaRowDecision::NO_VOTE        => 'We never stored a vote account for it. Its identity address belongs to one now. ' . self::NO_BUTTON,
            SolanaRowDecision::HISTORY        => $state === SolanaRowDecision::SUSPECTED
                ? 'The credit history of its vote account is not the one we stored. We are checking this with two services. Nothing to do yet.'
                : 'The credit history of its vote account is not the one we stored. Two services confirm it. ' . self::NO_BUTTON,
            SolanaRowDecision::FORMER_ADDRESS => 'It is new in the list, but another validator had its identity address before: ' . $formerOf . '. So we did not add it, and it has no page here. There is no button for this yet. Please tell the BCC developers today, and give them the vote account.',
            default                           => 'We could not compare its credit history for more than ' . SolanaVoteGate::UNCLEAR_DAYS . ' days. Its page cannot be claimed until that works. Nothing to do.',
        };
    }

    public static function render(): void
    {
        $result = isset($_GET['solana_result']) && is_string($_GET['solana_result']) ? sanitize_key($_GET['solana_result']) : '';
        $ref    = isset($_GET['ref']) && is_string($_GET['ref']) ? sanitize_text_field(wp_unslash($_GET['ref'])) : '';
        $notice = self::noticeFor($result, $ref);
        $brake  = is_array(get_option(SolanaVoteGate::BRAKE_OPTION, null));

        if ($notice !== null) {
            self::notice($notice['type'], $notice['message']);
        }
        try {
            $cases = SolanaVoteRepository::openCases(SolanaVoteGate::unclearBefore(), !$brake, self::LIMIT);
        } catch (\Throwable) {
            self::notice('error', 'The list of Solana validators that need a look could not be read. Please reload the page.');

            return;
        }
        if ($brake) {
            self::notice('error', 'More than one in ten Solana validators do not match what we stored. That points to a fault in the answer we got, not to the validators. We open no new cases until it is over. Please tell the BCC developers today that you see this warning.');
        }
        $full  = count($cases) === self::LIMIT;
        $cases = [...SolanaVoteGate::heldBack(get_option(SolanaVoteGate::HELD_BACK_OPTION, [])), ...$cases];
        if ($cases === []) {
            return;
        }
        ?>
        <h2>Solana validators that need a look</h2>
        <p style="max-width:820px">
            We recognise a Solana validator by its vote account. When something about it does not match,
            it waits here. While it waits, its page, owner and reviews stay as they are, and nobody can claim it.
            <?php echo count($cases) > 1 ? 'If several show the same text, one message is enough.' : ''; ?>
        </p>
        <div style="overflow-x:auto;max-width:1100px" role="region" aria-label="Solana validators that need a look" tabindex="0">
        <table class="widefat striped">
            <thead>
                <tr>
                    <th scope="col">Validator</th>
                    <th scope="col">What happened</th>
                    <th scope="col">Identity address</th>
                    <th scope="col">Vote account</th>
                    <th scope="col">Waiting since (UTC)</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($cases as $case): ?>
                <tr>
                    <td><strong><?php echo esc_html($case['moniker'] ?? $case['operator_address']); ?></strong></td>
                    <td style="min-width:220px"><?php echo esc_html(self::explain($case['case_kind'], $case['case_state'], $case['former_of'])); ?></td>
                    <td><?php self::storedAndSeen($case['operator_address'] !== '' ? $case['operator_address'] : null, $case['seen_identity']); ?></td>
                    <td><?php self::storedAndSeen($case['vote_account'], $case['seen_vote']); ?></td>
                    <td><?php echo esc_html(substr($case['since'], 0, 16)); ?></td>
                    <td><?php self::action($case); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if ($full): ?>
            <p><?php echo esc_html('These are the ' . self::LIMIT . ' that have waited the longest.'); ?></p>
        <?php endif;
    }

    /** @param SolanaCase $case */
    private static function action(array $case): void
    {
        if ($case['case_kind'] !== SolanaRowDecision::NEW_IDENTITY || $case['seen_identity'] === null) {
            echo '—';

            return;
        }
        $id = $case['validator_id'];
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
              onsubmit="return confirm('Give this validator its new identity address? We ask two services first. Its page, owner and reviews stay as they are.');">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <input type="hidden" name="validator_id" value="<?php echo esc_attr((string) $id); ?>">
            <input type="hidden" name="seen_identity" value="<?php echo esc_attr($case['seen_identity']); ?>">
            <?php wp_nonce_field(self::ACTION . '_' . $id); ?>
            <button type="submit" class="button button-primary">Use the new address</button>
        </form>
        <?php
    }

    private static function storedAndSeen(?string $stored, ?string $seen): void
    {
        printf('Stored: <code style="word-break:break-all">%s</code>', esc_html($stored ?? 'none'));
        if ($seen !== null && $seen !== $stored) {
            printf('<br>Now: <code style="word-break:break-all">%s</code>', esc_html($seen));
        }
    }

    private static function notice(string $type, string $message): void
    {
        printf('<div class="notice notice-%s"><p>%s</p></div>', esc_attr($type), esc_html($message));
    }
}
