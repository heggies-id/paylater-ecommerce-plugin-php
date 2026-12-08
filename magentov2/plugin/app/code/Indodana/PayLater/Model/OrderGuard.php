<?php

namespace Indodana\PayLater\Model;

use Indodana\PayLater\Model\Ui\ConfigProvider;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;

/**
 * Finds the checkout session's last order and tells whether it is still an unpaid Indodana order.
 */
class OrderGuard
{
  public function __construct(
    private readonly CheckoutSession $checkoutSession,
    private readonly OrderFactory $orderFactory
  ) {
  }

  public function getLastOrder(): ?Order
  {
    $incrementId = $this->checkoutSession->getLastRealOrderId();
    if (!$incrementId) {
      return null;
    }

    $order = $this->orderFactory->create()->loadByIncrementId($incrementId);

    return $order->getId() ? $order : null;
  }

  public function isUnpaidIndodanaOrder(Order $order): bool
  {
    $payment = $order->getPayment();

    // With payment_action "authorize" an unpaid order is already in state "processing",
    // so check for an invoice instead of the state. canInvoice() is false for orders that
    // are canceled, closed, complete or on hold.
    return $payment !== null
      && $payment->getMethod() === ConfigProvider::CODE
      && !$order->hasInvoices()
      && $order->canInvoice();
  }
}
