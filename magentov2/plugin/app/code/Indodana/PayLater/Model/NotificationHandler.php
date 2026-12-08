<?php

namespace Indodana\PayLater\Model;

use Indodana\PayLater\Helper\Data;
use Indodana\PayLater\Helper\Transaction;
use IndodanaCommon\IndodanaConstant;
use IndodanaCommon\IndodanaHelper;
use IndodanaCommon\IndodanaLogger;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;

/**
 * Handles Indodana's payment notification (approvedNotificationUrl).
 *
 * Shared by the REST endpoint (Model\Api\Notify, the URL sent at checkout) and the
 * frontend controller (Controller\Index\Notify). Returns the response body instead of
 * printing it, so each entry point sends exactly one response.
 */
class NotificationHandler
{
  public function __construct(
    private readonly Transaction $transaction,
    private readonly Data $helper,
    private readonly OrderFactory $orderFactory,
    private readonly TransactionFactory $dbTransactionFactory,
    private readonly LockManagerInterface $lockManager,
    // Not used directly: defines INDODANA_LOG_DIR for IndodanaLogger
    LogDirInitializer $logDirInitializer
  ) {
  }

  /**
   * @return array{status: string, message: string}
   */
  public function handle(string $namespace): array
  {
    $requestHeaders = IndodanaHelper::getRequestHeaders();
    IndodanaLogger::info(sprintf(
      '%s Request headers: %s',
      $namespace,
      json_encode($this->redactHeaders($requestHeaders))
    ));

    // The webhook is server-to-server without CSRF protection, so this check is its only guard
    $authToken = IndodanaHelper::getAuthToken($requestHeaders, $namespace);
    if (!$this->transaction->getIndodanaCommon()->isValidAuthToken($authToken)) {
      return $this->respond('REJECTED', 'Invalid request authorization', $namespace);
    }

    $requestBody = IndodanaHelper::getRequestBody();
    IndodanaLogger::info(sprintf('%s Request body: %s', $namespace, json_encode($requestBody)));

    if (
      !is_array($requestBody)
      || !isset($requestBody['transactionStatus'], $requestBody['merchantOrderId'])
      || !is_scalar($requestBody['transactionStatus'])
      || !is_scalar($requestBody['merchantOrderId'])
    ) {
      return $this->respond('REJECTED', 'Invalid request body', $namespace);
    }

    $transactionStatus = (string) $requestBody['transactionStatus'];
    $merchantOrderId = (string) $requestBody['merchantOrderId'];

    $order = $this->findOrder($merchantOrderId);
    if ($order === null) {
      return $this->respond('REJECTED', "Order not found for merchant order id: {$merchantOrderId}", $namespace);
    }

    if (!in_array($transactionStatus, IndodanaConstant::getSuccessTransactionStatuses(), true)) {
      return $this->respond(
        'REJECTED',
        "Invalid transaction status: {$transactionStatus} for merchant order id: {$merchantOrderId}",
        $namespace
      );
    }

    // Two notifications for the same order can arrive together: serialize them per order
    $lockName = 'indodana_notify_' . $order->getIncrementId();
    if (!$this->lockManager->lock($lockName, 10)) {
      return $this->respond('REJECTED', "Order is being processed: {$merchantOrderId}", $namespace, 503);
    }

    try {
      // Re-read inside the lock, so a notification that just finished is seen
      $order = $this->findOrder($merchantOrderId);

      // Indodana may send the same notification more than once. Invoice the order only once.
      if ($order->hasInvoices()) {
        IndodanaLogger::info(sprintf('%s Order %s is already invoiced, skipping', $namespace, $merchantOrderId));

        return $this->respond('OK', 'OK', $namespace);
      }

      if (!$order->canInvoice()) {
        IndodanaLogger::error(sprintf(
          '%s Success notification for an order that cannot be invoiced: %s (state: %s)',
          $namespace,
          $merchantOrderId,
          $order->getState()
        ));

        return $this->respond(
          'REJECTED',
          "Order cannot be invoiced for merchant order id: {$merchantOrderId} (state: {$order->getState()})",
          $namespace
        );
      }

      $this->handleSuccessOrder($order);
    } catch (\Throwable $e) {
      IndodanaLogger::error(sprintf('%s Error: %s', $namespace, $e->getMessage()));

      // 500 so that Indodana retries
      return $this->respond('REJECTED', 'Internal error', $namespace, 500);
    } finally {
      $this->lockManager->unlock($lockName);
    }

    return $this->respond('OK', 'OK', $namespace);
  }

  private function redactHeaders(array $headers): array
  {
    $sensitive = ['authorization', 'x-signature', 'cookie'];
    foreach ($headers as $name => $value) {
      if (in_array(strtolower((string) $name), $sensitive, true)) {
        $headers[$name] = '[REDACTED]';
      }
    }

    return $headers;
  }

  /**
   * merchantOrderId is the order's increment ID with Transaction::PREVIX_ORDERID in front
   * (see Transaction::checkOut).
   */
  private function findOrder(string $merchantOrderId): ?Order
  {
    $prefix = Transaction::PREVIX_ORDERID;
    $incrementId = ($prefix !== '' && str_starts_with($merchantOrderId, $prefix))
      ? substr($merchantOrderId, strlen($prefix))
      : $merchantOrderId;

    if ($incrementId === '') {
      return null;
    }

    $order = $this->orderFactory->create()->loadByIncrementId($incrementId);

    return $order->getId() ? $order : null;
  }

  private function handleSuccessOrder(Order $order): void
  {
    $invoice = $order->prepareInvoice()
      ->setTransactionId($order->getId())
      ->addComment('Transaction is successfully processed by Indodana');
    $invoice->setRequestedCaptureCase(Invoice::CAPTURE_OFFLINE);
    $invoice->register();

    $order->addCommentToStatusHistory(
      'Order on Indodana is successfully completed',
      $this->helper->getDefaultOrderSuccessStatus()
    );

    // Save the invoice and the order (with its new status) in one DB transaction
    $this->dbTransactionFactory->create()
      ->addObject($invoice)
      ->addObject($order)
      ->save();
  }

  private function respond(string $status, string $message, string $namespace, int $httpCode = 200): array
  {
    $response = ['status' => $status, 'message' => $message];
    if ($httpCode !== 200) {
      http_response_code($httpCode);
    }
    IndodanaLogger::info(sprintf('%s Response: %s', $namespace, json_encode($response)));

    return $response;
  }
}
