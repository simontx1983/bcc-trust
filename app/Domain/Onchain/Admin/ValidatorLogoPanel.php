<?php
/**
 * ValidatorLogoPanel — Chains ▸ Validator logos.
 *
 * Logos are fetched automatically from what operators publish, so staff need
 * a way to take one down (every chain's, not only Solana's) and to put it
 * back. An operator's own upload is a different picture that outranks this
 * one, and nothing here touches it.
 *
 * @package BCC\Trust\Onchain\Admin
 */

namespace BCC\Trust\Onchain\Admin;

use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\ValidatorLogoService;
use BCC\Trust\Onchain\Support\LocalUploadUrl;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-import-type ChainRow from \BCC\Trust\Onchain\Repositories\ChainRepository
 */
final class ValidatorLogoPanel
{
    public const SUBTAB        = 'logos';
    public const ACTION_REMOVE = 'bcc_validator_logo_remove';
    public const ACTION_ALLOW  = 'bcc_validator_logo_allow';

    private const SEARCH_LIMIT  = 20;
    private const REMOVED_LIMIT = 50;

    public static function register_actions(): void
    {
        add_action('admin_post_' . self::ACTION_REMOVE, [self::class, 'handle_remove']);
        add_action('admin_post_' . self::ACTION_ALLOW, [self::class, 'handle_allow']);
    }

    public static function handle_remove(): void
    {
        self::handle(self::ACTION_REMOVE, 'admin_remove_validator_logo', [ValidatorLogoService::class, 'remove']);
    }

    public static function handle_allow(): void
    {
        self::handle(self::ACTION_ALLOW, 'admin_allow_validator_logo', [ValidatorLogoService::class, 'allow']);
    }

    /**
     * @param callable(int): string $run
     */
    private static function handle(string $action, string $auditAction, callable $run): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();

        $validatorId = isset($_POST['validator_id']) ? (int) $_POST['validator_id'] : 0;
        AdminActionSupport::requireNonce($action . '_' . $validatorId);

        $search = isset($_POST['logo_q']) && is_string($_POST['logo_q'])
            ? sanitize_text_field(wp_unslash($_POST['logo_q']))
            : '';

        $args = [];
        try {
            $result = $validatorId > 0 ? $run($validatorId) : 'not_found';
            if ($result !== 'not_found') {
                AdminActionSupport::audit($auditAction, 'validator', $validatorId, ['result' => $result]);
            }
        } catch (\Throwable $e) {
            $result      = 'failed';
            $args['ref'] = AdminActionSupport::failure($e, $auditAction . '_failed', 'validator', $validatorId);
        }

        wp_safe_redirect(add_query_arg(
            array_merge($args, [
                'page'        => ChainsPage::PAGE_SLUG,
                'subtab'      => self::SUBTAB,
                'logo_result' => $result,
                'logo_q'      => rawurlencode($search),
            ]),
            admin_url('admin.php')
        ));
        exit;
    }

    /** @return array{type: string, message: string}|null */
    public static function noticeFor(string $result, string $ref): ?array
    {
        return match ($result) {
            'removed'           => ['type' => 'success', 'message' => 'Logo removed. It will not be fetched again unless you allow it.'],
            'removed_file_kept' => ['type' => 'warning', 'message' => 'Logo removed from the validator and it will not be fetched again. Its file was not one this feature created, so it was left in the Media Library.'],
            'restored'          => ['type' => 'success', 'message' => 'Allowed again. The logo was fetched and is showing.'],
            'allowed'           => ['type' => 'info', 'message' => 'Allowed again. No picture could be fetched just now; it will be tried on a later run.'],
            'not_found'         => ['type' => 'error', 'message' => 'Nothing changed: that validator was not found, or its logo was not removed.'],
            'failed'            => ['type' => 'error', 'message' => 'That did not work. Reference: ' . $ref],
            default             => null,
        };
    }

    /**
     * @param list<ChainRow> $chains
     */
    public static function render(array $chains): void
    {
        $search = isset($_GET['logo_q']) && is_string($_GET['logo_q'])
            ? sanitize_text_field(wp_unslash($_GET['logo_q']))
            : '';
        $result = isset($_GET['logo_result']) && is_string($_GET['logo_result']) ? sanitize_key($_GET['logo_result']) : '';
        $ref    = isset($_GET['ref']) && is_string($_GET['ref']) ? sanitize_text_field(wp_unslash($_GET['ref'])) : '';
        $notice = self::noticeFor($result, $ref);

        $chainNames = [];
        foreach ($chains as $chain) {
            $chainNames[(int) $chain->id] = (string) $chain->name;
        }

        $found   = $search !== '' ? ValidatorRepository::searchForLogoStaff($search, self::SEARCH_LIMIT) : [];
        $removed = ValidatorRepository::removedLogos(self::REMOVED_LIMIT);
        ?>
        <?php if ($notice !== null): ?>
            <div class="notice notice-<?php echo esc_attr($notice['type']); ?> is-dismissible">
                <p><?php echo esc_html($notice['message']); ?></p>
            </div>
        <?php endif; ?>

        <p style="max-width:820px">
            Validator logos are fetched automatically from what operators publish on-chain.
            Remove one that should not be shown: its file is deleted and it is not fetched
            again until you allow it. A picture the operator uploaded to their own page is
            not affected.
        </p>

        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
            <input type="hidden" name="page" value="<?php echo esc_attr(ChainsPage::PAGE_SLUG); ?>">
            <input type="hidden" name="subtab" value="<?php echo esc_attr(self::SUBTAB); ?>">
            <label for="bcc-logo-q"><strong>Find a validator by name or full address</strong></label><br>
            <input type="search" id="bcc-logo-q" name="logo_q" class="regular-text" value="<?php echo esc_attr($search); ?>">
            <button type="submit" class="button">Search</button>
        </form>

        <?php if ($search !== ''): ?>
            <h2>Search results</h2>
            <?php self::render_table($found, $chainNames, $search, 'No validator matches that name or address.'); ?>
        <?php endif; ?>

        <h2>Removed logos</h2>
        <?php self::render_table($removed, $chainNames, $search, 'No logo has been removed.'); ?>
        <?php
    }

    /**
     * @param list<object{id: string, chain_id: string, operator_address: string, moniker: string|null, logo_url: string|null, logo_source_ref: string|null}> $rows
     * @param array<int, string> $chainNames
     */
    private static function render_table(array $rows, array $chainNames, string $search, string $empty): void
    {
        if ($rows === []) {
            echo '<p>' . esc_html($empty) . '</p>';
            return;
        }
        ?>
        <table class="widefat striped" style="max-width:1100px">
            <thead>
                <tr>
                    <th scope="col">Validator</th>
                    <th scope="col">Chain</th>
                    <th scope="col">Automatic logo</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row):
                $id       = (int) $row->id;
                $name     = (string) $row->moniker !== '' ? (string) $row->moniker : $row->operator_address;
                $logo     = (string) LocalUploadUrl::rebase($row->logo_url);
                $isGone   = $row->logo_source_ref === ValidatorRepository::LOGO_REMOVED_REF;
                $action   = $isGone ? self::ACTION_ALLOW : self::ACTION_REMOVE;
            ?>
                <tr>
                    <td>
                        <strong><?php echo esc_html($name); ?></strong><br>
                        <code><?php echo esc_html($row->operator_address); ?></code>
                    </td>
                    <td><?php echo esc_html($chainNames[(int) $row->chain_id] ?? (string) $row->chain_id); ?></td>
                    <td>
                        <?php if ($isGone): ?>
                            Removed by staff
                        <?php elseif ($logo !== ''): ?>
                            <img src="<?php echo esc_url($logo); ?>" alt="<?php echo esc_attr('Logo of ' . $name); ?>"
                                 width="48" height="48" style="object-fit:cover">
                        <?php else: ?>
                            None
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($isGone || $logo !== ''): ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                                  <?php if (!$isGone): ?>
                                  onsubmit="return confirm('Remove this logo? The file is deleted and it is not fetched again until you allow it.');"
                                  <?php endif; ?>>
                                <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
                                <input type="hidden" name="validator_id" value="<?php echo esc_attr((string) $id); ?>">
                                <input type="hidden" name="logo_q" value="<?php echo esc_attr($search); ?>">
                                <?php wp_nonce_field($action . '_' . $id); ?>
                                <button type="submit" class="button">
                                    <?php echo esc_html($isGone ? 'Allow again' : 'Remove logo'); ?>
                                </button>
                            </form>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}
