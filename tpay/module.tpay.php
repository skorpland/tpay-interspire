<?php

class CHECKOUT_TPAY extends ISC_CHECKOUT_PROVIDER
{
	/*
		The Tpay merchannt Key
	*/
	public $_id = "checkout_tpay";
	private $_merchanntid = 0;

	/*
		The salt to verify the order
	*/
	private $_salt = "";

	/*
		Should the order be passed through in test mode?
	*/
	private $_testmode = "";

	/**
	 * @var boolean Does this provider support orders from more than one vendor?
	 */
	protected $supportsVendorPurchases = true;

	/**
	 * The constructor.
	 */
	 
	public function __construct()
	{
		// Setup the required variables for the Tpay checkout module
		parent::__construct();
		$this->SetName(GetLang('TpayName'));
		$this->SetImage("tpay_logo.png");
		$this->SetDescription(GetLang('TpayDesc'));
		$this->SetHelpText(sprintf(GetLang('TpayHelp'), $GLOBALS['ShopPathSSL']));
		$this->_height = 0;
	}

	/**
	 * Set up the configuration options for this module.
	 */
	public function SetCustomVars()
	{

		$this->_variables['displayname'] = array("name" => "Display Name",
		   "type" => "textbox",
		   "help" => GetLang('DisplayNameHelp'),
		   "default" => $this->GetName(),
		   "required" => true
		);

		$this->_variables['merchanntid'] = array("name" => "Merchant Id",
		   "type" => "textbox",
		   "help" => GetLang('TpayMerchantdHelp'),
		   "default" => "",
		   "required" => true
		);


        $this->_variables['merchanntkey'] = array("name" => "Merchant Key",
		   "type" => "textbox",
		   "help" => GetLang('TpayMerchantdHelp'),
		   "default" => "",
		   "required" => true
		);

		$this->_variables['salt'] = array("name" => "Merchant Salt",
		   "type" => "textbox",
		   "help" => GetLang('TpayHashHelp'),
		   "default" => "",
		   "required" => true
		);

		$this->_variables['ipnsecret'] = array("name" => "IPN Secret",
		   "type" => "textbox",
		   "help" => GetLang('TpayHashHelp'),
		   "default" => "",
		   "required" => true
		);



		$this->_variables['test_mode'] = array("name" => "Test Mode",
		   "type" => "dropdown",
		   "help" => GetLang('TpayTestModeHelp'),
		   "default" => "no",
		   "required" => true,
		   "options" => array(GetLang('TpayTestModeNo') => "NO",
						  GetLang('TpayTestModeYes') => "YES"
			),
			"multiselect" => false
		);
	}

	/**
	*	Redirect the customer to Tpay's site to enter their payment details
	*/
	public function TransferToProvider()
	{
		$total = $this->GetGatewayAmount();
		$this->_merchanntid = trim($this->GetValue("merchanntid"));
		$this->_salt = trim($this->GetValue("salt"));
		
		
		
		$testmode_on = $this->GetValue("test_mode");

		$orders = $this->GetOrders();
		reset($orders);
		$order = current($orders);

        $orderId = $order['orderid'];
        $txnid = $orderId;

		$billingDetails = $this->GetBillingDetails();
        $productInfo = 'Order #' . $orderId;
        $currency = 'INR';
        if (function_exists('GetDefaultCurrency')) {
            $defCurr = GetDefaultCurrency();
            if (!empty($defCurr['currencycode'])) {
                $currency = strtoupper($defCurr['currencycode']);
            }
        }

		$callbackUrl = $GLOBALS['ShopPath'] . '/checkout.php?action=gateway_ping&provider=' . $this->GetId();
		$hiddenFields = array(
			'merchant_id' => $this->_merchanntid,
			'order_id'    => $txnid,
			'amount'      => number_format((float) $total, 2, '.', ''),
			'currency'    => $currency,
			'item_name'   => $productInfo,
			'name'        => trim(($billingDetails['ordbillfirstname'] ?? '') . ' ' . ($billingDetails['ordbilllastname'] ?? '')),
			'email'       => $billingDetails['ordbillemail'] ?? '',
			'contact'     => $billingDetails['ordbillphone'] ?? '',
			'return_url'  => $callbackUrl,
			'cancel_url'  => $callbackUrl,
			'notify_url'  => $callbackUrl,
			'test_mode'   => ($testmode_on == 'YES') ? 1 : 0,
		);

		$this->RedirectToProvider('https://api.21t.cc/payment-form', $hiddenFields);
	}

	public function ProcessGatewayPing()
	{
		$response = $_REQUEST;

		if (isset($response['status'])) {
			$session = $response['SHOP_ORDER_TOKEN'] ?? $this->GetOrderToken();
			if ($session) {
				$this->SetOrderData(LoadPendingOrdersByToken($session));
			}

			$ipn_secret     = trim((string) $this->GetValue("ipnsecret"));
			$amount         = (string) ($response['amt'] ?? ($response['amount'] ?? ''));
			$txnid          = (string) ($response['order_id'] ?? ($response['txnid'] ?? ''));
			$orderId        = $txnid;
			$tpay_signature = (string) ($response['tpay_signature'] ?? '');
			$currency       = (string) ($response['curr'] ?? ($response['currency'] ?? 'INR'));
			$received       = (string) ($response['received'] ?? ($amount . $currency));
			$payId          = (string) ($response['tpay_payment_id'] ?? '');
			$status         = (string) $response['status'];

			$local_signature = md5($txnid . $currency . $amount . $received . $ipn_secret . $status);
			$hmac_signature  = ($ipn_secret !== '' && $payId !== '')
				? hash_hmac('sha256', $txnid . '|' . $payId, $ipn_secret)
				: '';
			$sigValid = $ipn_secret !== '' && $tpay_signature !== '' && (
				hash_equals($local_signature, $tpay_signature)
				|| ($hmac_signature !== '' && hash_equals($hmac_signature, $tpay_signature))
			);

			if (strtolower($status) === 'captured') {
				if ($sigValid) {
					UpdateOrderStatus($orderId, ORDER_STATUS_PENDING, true, false);
					$GLOBALS['ISC_CLASS_LOG']->LogSystemSuccess(array('payment', $this->GetName()), GetLang('TpaySuccess'));
					header("Location:finishorder.php");
					exit;
				} else {
					$GLOBALS['ISC_CLASS_LOG']->LogSystemSuccess(array('payment', $this->GetName()), GetLang('TpayDeclined'));
					UpdateOrderStatus($orderId, ORDER_STATUS_DECLINED, true, false);
					header("Location:finishorder.php");
					exit;
				}
			} elseif (strtolower($status) === 'failed') {
				UpdateOrderStatus($orderId, ORDER_STATUS_DECLINED, false, false);
				header("Location:finishorder.php");
				exit;
			}
		} elseif (isset($response['tpay_payment_id']) || isset($response['order_id'])) {
			$orderId = (string) ($response['order_id'] ?? ($response['txnid'] ?? ($_GET['id'] ?? '')));
			$GLOBALS['ISC_CLASS_LOG']->LogSystemError(array('payment', $this->GetName()), GetLang('TpayFailure'), 'Payment cancelled or incomplete');
			if ($orderId !== '') {
				UpdateOrderStatus($orderId, ORDER_STATUS_CANCELLED, false, false);
			}
			header("Location:cart.php");
			exit;
		}
	}

	

	
	public function GetOrderToken()
	{
		return @$_COOKIE['SHOP_ORDER_TOKEN'];
	}
}