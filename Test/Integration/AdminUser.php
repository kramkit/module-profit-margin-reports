<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Test\Integration;

use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Acl;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\ObjectManager;
use Magento\User\Model\User;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/** Bind a fixture identity to the real Admin session without changing ACL permissions or saving accounts. */
trait AdminUser
{
    /** @var array|null */
    private ?array $previousAdminSession = null;

    /** @var Acl|null */
    private ?Acl $previousAdminAcl = null;

    /** @var Session|null */
    private ?Session $reportAdminSession = null;

    #[Before]
    protected function authenticateReportAdministrator(): void
    {
        $manager = ObjectManager::getInstance();
        $session = $manager->get(Session::class);
        $this->reportAdminSession = $session;
        $this->previousAdminSession = $session->getData();
        $this->previousAdminAcl = $session->getAcl();
        $user = $manager->create(User::class)->getCollection()
            ->addFieldToFilter('is_active', 1)->setOrder('user_id', 'ASC')->setPageSize(1)->getFirstItem();
        if (!(int)$user->getId()) {
            // Store visibility requires an actor identity; no action permission is invented for this fallback.
            $user = $manager->create(User::class)->setId(2147483647)->setIsActive(1);
        }
        $session->setUser($user);
        $session->setAcl($manager->get(Builder::class)->getAcl());
        self::assertTrue((bool)$session->isLoggedIn());
    }

    #[After]
    protected function restoreReportAdministrator(): void
    {
        if ($this->reportAdminSession === null || $this->previousAdminSession === null) {
            return;
        }
        $this->reportAdminSession->_resetState();
        $this->reportAdminSession->setData($this->previousAdminSession);
        if ($this->previousAdminAcl !== null) {
            $this->reportAdminSession->setAcl($this->previousAdminAcl);
        }
        $this->reportAdminSession = null;
        $this->previousAdminSession = null;
        $this->previousAdminAcl = null;
    }
}
