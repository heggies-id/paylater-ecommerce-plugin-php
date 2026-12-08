<?php

namespace Indodana\PayLater\Controller\Index;

use Exception;
use Indodana\PayLater\Helper\Transaction;
use Indodana\PayLater\Model\LogDirInitializer;
use IndodanaCommon\IndodanaLogger;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class Paymentoptions extends \Magento\Framework\App\Action\Action implements HttpPostActionInterface
{
    private const DEFAULT_ERROR_MESSAGE = 'Nilai transaksi Anda tidak sesuai dengan ketentuan penggunaan Indodana Paylater';

    public function __construct(
        Context $context,
        // Not used directly: defines INDODANA_LOG_DIR for IndodanaLogger
        LogDirInitializer $logDirInitializer,
        private readonly JsonFactory $jsonResultFactory,
        private readonly Transaction $transaction,
        private readonly CheckoutSession $checkoutSession
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $namespace = '[MagentoV2-Indodana\PayLater\Controller\Index\Paymentoptions\execute]';
        $quote = $this->checkoutSession->getQuote();
        $isError = false;
        $installment = [];

        try {
            $installment = $this->transaction->getInstallmentOptions($quote);
        } catch (Exception $e) {
            // Log the details; the customer only sees the generic message
            IndodanaLogger::error(sprintf('%s Error: %s', $namespace, $e->getMessage()));
            $isError = true;
        }

        $totalOrder = $this->transaction->getTotalAmount($quote);

        return $this->jsonResultFactory->create()->setData([
            'Installment' => $installment,
            'OrderID' => $quote->getId(),
            'CurCode' => $this->transaction->getOrderCurrencyCode(),
            'PassMinAmount' => $this->transaction->getMinimumTotalAmount() < $totalOrder,
            'PassMaxItemPrice' => $totalOrder <= $this->transaction->getMaximumTotalAmount(),
            'IsError' => $isError,
            'ErrMsg' => self::DEFAULT_ERROR_MESSAGE,
        ]);
    }
}
