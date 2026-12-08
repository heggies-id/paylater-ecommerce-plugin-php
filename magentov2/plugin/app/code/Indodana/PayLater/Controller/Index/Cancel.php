<?php

namespace Indodana\PayLater\Controller\Index;

use Exception;
use Indodana\PayLater\Helper\Data;
use Indodana\PayLater\Model\LogDirInitializer;
use Indodana\PayLater\Model\OrderGuard;
use IndodanaCommon\IndodanaLogger;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * cancellationRedirectUrl: Indodana sends the customer's browser here (GET) when they
 * cancel or fail the payment. Cancels the session's last order, but only while it
 * is still an unpaid (not invoiced) Indodana order, so a stray or cross-site request cannot fail a paid order.
 */
class Cancel extends \Magento\Framework\App\Action\Action implements HttpGetActionInterface
{
    public function __construct(
        Context $context,
        // Not used directly: defines INDODANA_LOG_DIR for IndodanaLogger
        LogDirInitializer $logDirInitializer,
        private readonly RedirectFactory $redirectFactory,
        private readonly CheckoutSession $checkoutSession,
        private readonly OrderGuard $orderGuard,
        private readonly Data $helper,
        private readonly OrderRepositoryInterface $orderRepository
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $namespace = '[MagentoV2-Indodana\PayLater\Controller\Index\Cancel\execute]';

        try {
            $order = $this->orderGuard->getLastOrder();
            if ($order !== null && $this->orderGuard->isUnpaidIndodanaOrder($order)) {
                // Cancel for real (state, stock, coupon), not just set a status label
                $order->cancel();
                $order->addCommentToStatusHistory(
                    'Failed to complete order on Indodana',
                    $this->helper->getDefaultOrderFailedStatus()
                );
                $this->orderRepository->save($order);
                $this->checkoutSession->restoreQuote();
            } elseif ($order !== null) {
                IndodanaLogger::warning(sprintf(
                    '%s Order %s not changed (state: %s)',
                    $namespace,
                    $order->getIncrementId(),
                    $order->getState()
                ));
            }
        } catch (Exception $e) {
            IndodanaLogger::error(sprintf('%s Error Msg : %s', $namespace, $e->getMessage()));
        }

        return $this->redirectFactory->create()->setPath('checkout/cart');
    }
}
