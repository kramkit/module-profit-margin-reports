<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Controller\Adminhtml\Sync;

use KramKit\ProfitMarginReports\Controller\Adminhtml\Report\Index as ReportIndex;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProfitMarginReports::sync';

    /**
     * Require both synchronization and report access.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(ReportIndex::ADMIN_RESOURCE);
    }

    /**
     * Render the read-only synchronization page.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('KramKit_ProfitMarginReports::sync');
        $page->getConfig()->getTitle()->prepend((string)__('Cost Synchronization'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        return $page;
    }
}
