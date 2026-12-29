<?php
declare(strict_types=1);

namespace KramKit\ProfitMarginReports\Controller\Adminhtml\Book;

use Magento\Backend\App\Action;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_ProfitMarginReports::view';

    /**
     * Render the private financial period browser.
     */
    public function execute(): Page
    {
        /** @var Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('KramKit_ProfitMarginReports::book');
        $page->getConfig()->getTitle()->prepend((string)__('Financial Periods'));
        $page->setHeader('Cache-Control', 'private, no-store', true);
        return $page;
    }
}
