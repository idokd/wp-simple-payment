<?php
namespace SimplePayment\Engines;

use SimplePayment\SimplePayment;

use PayPal\Api\Amount;
use PayPal\Api\Item;
use PayPal\Api\ItemList;
use PayPal\Api\Payer;
use PayPal\Api\Payment;
use PayPal\Api\PaymentExecution;
use PayPal\Api\RedirectUrls;
use PayPal\Api\Transaction;
use PayPal\Auth\OAuthTokenCredential;
use PayPal\Exception\PayPalConnectionException;
use PayPal\Rest\ApiContext;

if (!defined("ABSPATH")) {
  exit; // Exit if accessed directly
}

class PayPal extends Engine {

  public static $name = 'PayPal';
  public $api = [
      'post' => 'https://www.paypal.com/cgi-bin/webscr',
      'sandbox' => [
          'post' => 'https://www.sandbox.paypal.com/cgi-bin/webscr'
      ]
  ];
  public $context;
  public $clientId;

  public static $domains = [
    'paypal.com',
    'www.paypal.com'
  ];

  public function __construct($params = null, $handler = null, $sandbox = true) {
    parent::__construct($params, $handler, $sandbox);

    $this->clientId = $this->param('client_id');
    $this->password = $this->param('client_secret');
    if ($this->clientId && $this->password) $this->context = $this->getApiContext($this->clientId, $this->password);
  }

  public function verify($transaction) {
    $this->transaction = is_array( $transaction ) ? $transaction['transaction_id'] : $transaction;
    if ( !$this->transaction || !$this->context ) return( false );
    $payment = Payment::get( $this->transaction, $this->context );
    if ($payment->getState() == 'failed') throw new \Exception( (string) $payment->getFailureReason(), 500 );
    return( $this->approved( $payment, $transaction ) );
  }

  // The payment is approved, and for the amount and currency of our transaction.
  protected function approved( $payment, $transaction ) {
    if ( !$payment || $payment->getState() != 'approved' ) return( false );
    if ( is_array( $transaction ) && !$this->amount_matches( $payment, $transaction ) ) return( false );
    $this->confirmation_code = $payment->getId();
    return( (bool) $this->confirmation_code );
  }

  protected function amount_matches( $payment, $transaction ) {
    $transactions = $payment->getTransactions();
    $amount = $transactions && isset( $transactions[0] ) ? $transactions[0]->getAmount() : null;
    return( $amount && $amount->getCurrency() && self::matches( $transaction, $amount->getTotal(), $amount->getCurrency() ) );
  }

  public function post_process($params) {
    //&paymentId=PAYID-LWNTCSI09697453H2945450G&token=EC-8A964303H1112514L&PayerID=DA5RML92QXCAE

    // Always the payment created for this transaction, never the paymentId of the request.
    $this->transaction = isset( $params['transaction_id'] ) ? $params['transaction_id'] : null;
    $this->save([
      'transaction_id' => $this->transaction,
      'url' => '',
      'status' => '',
      'description' => isset($_REQUEST['token']) ? $_REQUEST['token'] : null,
      'request' => json_encode($params),
      'response' => json_encode($_REQUEST)
    ]);
    // Fail closed: confirm with PayPal that the payment is actually approved before
    // accepting it. A forged callback (or engine=PayPal spoof) must not complete an order.
    if ( !$this->transaction || !$this->context ) return( false );
    $payment = $this->lookup();
    // The payer approved it on PayPal, it still has to be executed to be charged.
    if ( $payment && $payment->getState() == 'created' && !empty( $_REQUEST['PayerID'] ) && is_string( $_REQUEST['PayerID'] ) && $this->amount_matches( $payment, $params ) ) {
      $execution = new PaymentExecution();
      $execution->setPayerId( sanitize_text_field( $_REQUEST['PayerID'] ) );
      try {
        $payment = $payment->execute( $execution, $this->context );
      } catch ( \Exception $e ) {
        // The payer may have been charged all the same: a timeout, or another return of
        // the same customer got here first. Only PayPal can tell.
        $payment = $this->lookup();
        $state = $payment ? $payment->getState() : null;
        if ( $state == 'failed' || ( $state != 'approved' && self::declined( $e ) ) ) throw $e;
      }
    }
    // Anything but approved leaves the transaction pending, for the cron to verify.
    return( $this->approved( $payment, $params ) );
  }

  // The payment as PayPal has it now, or null when it cannot be retrieved.
  protected function lookup() {
    try {
      return( Payment::get( $this->transaction, $this->context ) );
    } catch ( \Exception $e ) {
      return( null );
    }
  }

  // PayPal refused to charge the payer, as opposed to an unknown outcome.
  protected static function declined( $e ) {
    $error = $e instanceof PayPalConnectionException ? json_decode( (string) $e->getData(), true ) : null;
    return( isset( $error[ 'name' ] ) && $error[ 'name' ] === 'INSTRUMENT_DECLINED' );
  }

  public function process($params) {
    if ( $this->context ) {
      return( $params[ 'url' ] );
    }
    $post = $params[ 'post' ];
    // Process the transaction, for example
    // - Call payment gateway API
    // - Redirect to the payment gateway url with params
    // Return FALSE if transaction failed
    echo '<form id="frm" action="' . esc_url( $this->sandbox ? $this->api[ 'sandbox'][ 'post' ] : $this->api[ 'post' ] ) . '" target="_top" method="post">';
    foreach ( $post as $key => $value ) {
        echo '<input type="hidden" name="' . esc_attr( $key ).'" value="' . esc_attr( $value ) . '">';
    }
    echo '</form><script>document.getElementById("frm").submit();</script>';
    die;
    return( true );
  }

  public function pre_process($params) {
    // no_shipping, lc, image_url

    // TODO : add additional known fields if known
    $this->transaction = $this->uuid();
    $amount = $params['amount'];
    $currency = isset($params[SimplePayment::CURRENCY]) ? $params[SimplePayment::CURRENCY] : $this->param('currency');
    $concept = $params['concept'];
    if ($this->context) {
      $payer = new Payer();
      $payer->setPaymentMethod( 'paypal' ); // $this->param('paypal_method')
      $item = ( new Item() )->setName( $concept )
        ->setCurrency( $currency )
        ->setQuantity( 1 )
        ->setPrice( $amount );
      $list = new ItemList();
      $list->setItems(array($item));
      $amnt = new Amount();
      $amnt->setCurrency($currency)->setTotal($amount);
      $transaction = new Transaction();
      $transaction->setAmount($amnt)
          ->setItemList($list)
          ->setDescription($concept)
          ->setInvoiceNumber($this->transaction);
      $redirectUrls = new RedirectUrls();
      $redirectUrls->setReturnUrl($this->url(SimplePayment::OPERATION_SUCCESS, $params))
        ->setCancelUrl($this->url(SimplePayment::OPERATION_CANCEL, $params));
        // TODO: add status usrl
      $payment = new Payment();
      $payment->setIntent("sale")
          ->setPayer($payer)
          ->setRedirectUrls($redirectUrls)
          ->setTransactions(array($transaction));
      try {
        $payment->create($this->context);
      } catch (Exception $e) {
        
      }
      $this->transaction = $payment->getId();
      $params['url'] = $payment->getApprovalLink();
    } 

    // for Express Checkout tradiaionl form post
    $post = [];
    $post['cmd'] = '_xclick'; // _cart, _xclick-subscriptions, _donations
    if ($this->param('hosted_button_id')) $post['hosted_button_id'] = $this->param('hosted_button_id');
    $post['charset'] = 'UTF-8';
    $post['item_name'] = $concept;
    $post['currency_code'] = $currency;
    $post['business'] = $this->param('business');
    $post['amount'] = $amount; // a3
    $post['return'] = $this->url(SimplePayment::OPERATION_SUCCESS, $params);
    $post['cancel_return'] = $this->url(SimplePayment::OPERATION_CANCEL, $params);
    $post['notify_url'] = $this->url(SimplePayment::OPERATION_STATUS, $params);
    $post['rm'] = '2';

    if (isset($params['payments']) && $params['payments'] == 'monthly') {
      $post['cmd'] = '_xclick-subscriptions';
      $post['src'] = 1;
      $post['a3'] = $amount;
      $post['p3'] = 1; // p3=  -- cycle length
      $post['t3'] = 'M'; // D,W, M, Y
      $post['sra'] = 1; // Retry if error 
      // $post['srt'] = 100; // number of recurrences to apply
      $post['bn'] = 'SimplePayment'; //  we do not have BN (partner account yet)

    }
    $params[ 'post' ] = $post;

    $post[ 'url' ] = $this->sandbox ? $this->api['sandbox']['post'] : $this->api['post'];
    $this->save([
      'transaction_id' => $this->transaction,
      'url' => $post['url'],
      'status' => null,
      'description' => 'Express Checkout',
      'request' => json_encode( $params ),
      'response' => null
    ]);
    return( $params );
  }

  public function setCallback($url) {
    $this->callback = $url;
  }

  protected function save($params) {
      return(parent::save($params));
  }

  function getApiContext($clientId, $clientSecret) {
    $apiContext = new ApiContext(new OAuthTokenCredential($clientId, $clientSecret));
    $apiContext->setConfig([
      'mode' => $this->sandbox ? 'sandbox' : 'live',
      //'log.LogEnabled' => true,
      //'log.FileName' => 'PayPal.log',
      //'log.LogLevel' => 'DEBUG', // PLEASE USE `INFO` LEVEL FOR LOGGING IN LIVE ENVIRONMENTS
      //'cache.enabled' => true,
      //'cache.FileName' => '/PaypalCache' // for determining paypal cache directory
      //'http.CURLOPT_CONNECTTIMEOUT' => 30
      //'http.headers.PayPal-Partner-Attribution-Id' => '123123123'
      //'log.AdapterFactory' => '\PayPal\Log\DefaultLogFactory' // Factory class implementing \PayPal\Log\PayPalLogFactory
      ]);
    return($apiContext);
  }

}
