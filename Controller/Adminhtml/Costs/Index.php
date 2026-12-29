<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Controller\Adminhtml\Costs;

use KramKit\ProfitMarginReports\Controller\Adminhtml\Report\Index as ReportIndex;
use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProfitMarginReports::import';

    /**
     * Require report access as well as cost import access.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(ReportIndex::ADMIN_RESOURCE);
    }

    /**
     * Render the cost entry page.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('KramKit_ProfitMarginReports::costs');
        $page->getConfig()->getTitle()->prepend((string)__('Actual Costs'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        return $page;
    }
}
