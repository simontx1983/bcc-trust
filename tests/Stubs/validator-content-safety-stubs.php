<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/strict-branding-read-stubs.php';
    if (!defined('BCC_TRUST_FRAUD_HIGH')) { define('BCC_TRUST_FRAUD_HIGH', 80); }
    final class PeepSoUser {}
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self { return new self(); }
        public function userInfoRepository(): \BCC\Trust\Core\Repositories\UserInfoRepository
        {
            return new \BCC\Trust\Core\Repositories\UserInfoRepository();
        }
        public function reputationRepository(): \BCC\Trust\Core\Repositories\ReputationRepository
        {
            return new \BCC\Trust\Core\Repositories\ReputationRepository();
        }
    }
}
