<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One plain-text notice to every administrator ({@see AdminRecipients}).
 *
 * @package BCC\Trust\Core\Support
 */
final class AdminMail
{
    /**
     * @param string $failureEvent the metric a failed send is counted under
     * @return int how many sends went out: BccMailer::send() answered true.
     *             Anything else (false, or no answer from an older bcc-core)
     *             counts as not sent.
     */
    public static function send(string $subject, string $body, string $failureEvent): int
    {
        $site = get_bloginfo('name') ?: 'BCC';
        $sent = 0;
        foreach (AdminRecipients::ids() as $adminId) {
            $user = get_userdata($adminId);
            if (!$user instanceof \WP_User || (string) $user->user_email === '') {
                continue;
            }
            $went = \BCC\Core\Mail\BccMailer::send(
                (string) $user->user_email,
                '[' . $site . '] ' . $subject,
                nl2br(esc_html($body)),
                $failureEvent
            );
            if ($went === true) {
                ++$sent;
            }
        }

        return $sent;
    }
}
