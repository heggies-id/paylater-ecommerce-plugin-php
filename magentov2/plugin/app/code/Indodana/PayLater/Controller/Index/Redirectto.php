<?php

namespace Indodana\PayLater\Controller\Index;

use Exception;
use Indodana\PayLater\Helper\Data;
use Indodana\PayLater\Helper\Transaction;
use Indodana\PayLater\Model\LogDirInitializer;
use Indodana\PayLater\Model\OrderGuard;
use IndodanaCommon\IndodanaLogger;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Called by the checkout JS after the order is placed. Creates the Indodana checkout
 * for the session's last order and returns the Indodana payment page URL.
 */
class Redirectto extends \Magento\Framework\App\Action\Action implements HttpPostActionInterface
{
    // Installment option IDs from Indodana, e.g. "30_days" or "3_months"
    private const PAYTYPE_PATTERN = '/^[A-Za-z0-9_.-]{1,64}$/';

    public function __construct(
        Context $context,
        // Not used directly: defines INDODANA_LOG_DIR for IndodanaLogger
        LogDirInitializer $logDirInitializer,
        private readonly JsonFactory $jsonResultFactory,
        private readonly Transaction $transaction,
        private readonly CheckoutSession $checkoutSession,
        private readonly OrderGuard $orderGuard,
        private readonly Data $helper,
        private readonly OrderRepositoryInterface $orderRepository
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $namespace = '[MagentoV2-Indodana\PayLater\Controller\Index\Redirectto\execute]';
        $result = $this->jsonResultFactory->create();

        $paytype = $this->getRequest()->getPost('paytype');
        if (!is_string($paytype) || preg_match(self::PAYTYPE_PATTERN, $paytype) !== 1) {
            IndodanaLogger::warning(sprintf('%s Invalid paytype: %s', $namespace, json_encode($paytype)));

            return $result->setHttpResponseCode(400)->setData([
                'success' => false,
                'message' => 'Silahkan pilih tenor cicilan',
            ]);
        }

        $order = $this->orderGuard->getLastOrder();
        if ($order === null) {
            IndodanaLogger::warning(sprintf('%s No last order in the checkout session', $namespace));

            return $result->setHttpResponseCode(404)->setData([
                'success' => false,
                'message' => 'Order not found',
            ]);
        }

        if (!$this->orderGuard->isUnpaidIndodanaOrder($order)) {
            IndodanaLogger::warning(sprintf(
                '%s Order %s is not an unpaid Indodana order (state: %s)',
                $namespace,
                $order->getIncrementId(),
                $order->getState()
            ));

            return $result->setHttpResponseCode(409)->setData([
                'success' => false,
                'message' => 'Order cannot be paid with Indodana',
            ]);
        }

        IndodanaLogger::info(sprintf('%s Order: %s, paytype: %s', $namespace, $order->getIncrementId(), $paytype));

        try {
            // Create the Indodana checkout first: only record "placed on Indodana" once it exists
            $redirectUrl = $this->transaction->checkOut($order, $paytype);

            $order->addCommentToStatusHistory(
                'Order has been placed on Indodana',
                $this->helper->getDefaultOrderPendingStatus()
            );
            $this->orderRepository->save($order);
        } catch (Exception $e) {
            IndodanaLogger::error(sprintf('%s Error: %s', $namespace, $e->getMessage()));

            // Nothing was created on Indodana: give the customer the cart back
            try {
                $order->cancel();
                $order->addCommentToStatusHistory(
                    'Failed to create the Indodana transaction',
                    $this->helper->getDefaultOrderFailedStatus()
                );
                $this->orderRepository->save($order);
                $this->checkoutSession->restoreQuote();
            } catch (Exception $cancelError) {
                IndodanaLogger::error(sprintf('%s Could not cancel order: %s', $namespace, $cancelError->getMessage()));
            }

            return $result->setHttpResponseCode(500)->setData([
                'success' => false,
                'message' => 'Gagal membuat transaksi Indodana. Silakan coba lagi.',
            ]);
        }

        return $result->setData([
            'success' => true,
            'Order' => $redirectUrl,
        ]);
    }
}
