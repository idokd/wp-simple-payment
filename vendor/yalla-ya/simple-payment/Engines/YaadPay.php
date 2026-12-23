<?php
namespace SimplePayment\Engines;

use SimplePayment\SimplePayment;
use Exception;
use DateTime;
use DateInterval;

if ( !defined( 'ABSPATH' ) ) {
  exit; // Exit if accessed directly
}

class YaadPay extends Engine {

  public static $name = 'YaadPay';
  public $interactive = true;
  protected $recurrAt = 'status'; // status, post, provider

  public static $supports = [ 'iframe', 'modal', 'tokenization' ];

  public static $methods = [ 'cc' ];

  public static $domains = [
    'icom.yaad.net',
  ]; // https://icom.yaad.net/p/

  public $api = [
    'live' => 'https://icom.yaad.net/p/',
    'sandbox' => 'https://icom.yaad.net/p/'
  ];

  public $terminal;
  public $username;
  public $password;
  public $apikey;

  const PAYMENT_ID = 'Order';

  const MESSAGES = [
    '901' => 'Terminal is not permitted to work in this method	No permission',
    '902' => 'Authentication error	A reference to the terminal differs from the authentication method defined',
    '903' => 'The number of payments configured in the terminal has been exceeded	For change please contact support',
    '999' => 'Comunication error - YaadPay',
    '998' => 'Deal canclled- YaadPay',
    '997' => 'Token is not valid',
    '996' => 'Terminal is not permitted to use token',
    '800' => 'Postpone charge',
    '700' => 'Approve without charge	Reserve a credit line without a deposit in J5',
    '600' => 'Receiving transaction details (J2)	Check card information - Check the integrity of the card number without checking the J2 frame',
    '990' => 'Card details are not fully readable, please pass the card again',
    '400' => 'Sum of Items differ from transaction amount	Parameter Amount and amount of items are not equal (Invoice module)',
    '401' => 'It is requierd to enter first or last name	you must send ClientName or ClientLName param',
    '402' => 'It is requierd to enter deal information',
  ];

  const CURRENCIES = [ 'ILS' => 1, 'USD' => 2, 'EUR' => 3, 'GBP' => 4 ] ; //'AUD' => 36,	'CAD' => 124, 'DKK' => 208, 'JPY' => 392, 'NZD' => 554, 'RUB' => 643, 'CHF' => 756, 'GBP' => 826 ];

  
  public function __construct( $params = null, $handler = null, $sandbox = true ) {
    parent::__construct( $params, $handler, $sandbox );
    $this->terminal = $this->param( 'terminal' );
    $this->username = $this->param( 'username' );
    $this->password = $this->param( 'password' );
    $this->apikey = $this->param( 'apikey' );
    $this->api = $this->api[ $this->sandbox ? 'sandbox' : 'live' ];
  }

  public function post( $url, $params, $headers = null, $fail = true  ) {
    $params[ 'Masof' ] = $this->terminal;
    // Let a caller override the signing credentials (e.g. APISign/VERIFY with the
    // dedicated verification key); otherwise fall back to the configured ones.
    if ( !isset( $params[ 'PassP' ] ) ) $params[ 'PassP' ] = $this->password;
    if ( !isset( $params[ 'KEY' ] ) ) $params[ 'KEY' ] = $this->apikey;
    return( parent::post( $url, $params, $headers, $fail ) );
  }

  public function payment_id( $params ) {
    $payment_id = parent::payment_id( $params );
    return( isset( $params[ self::PAYMENT_ID ] ) && $params[ self::PAYMENT_ID ] ? $params[ self::PAYMENT_ID ] : $payment_id );
  }

  public function process( $params ) {
    return( is_bool( $params ) ? $params : $this->api . '?' . http_build_query( $params ) );
  }

  // Confirm a payment server-side with YaadPay using APISign / VERIFY. The returned
  // callback carries the signed transaction fields (Id, CCode, Amount, ACode, Order,
  // ... , Sign); re-posting them with What=VERIFY makes YaadPay compare them with its own
  // records and reject tampered or forged data. It answers with a CCode only, so the
  // approval code (ACode) is taken from the fields it has just confirmed. Returns it when
  // the deal is approved, false otherwise. Without a signature to validate (e.g. a stored
  // row from the cron) there is nothing to verify.
  public function verify( $transaction = null ) {
    $data = is_array( $transaction ) ? $transaction : [];
    if ( !empty( $data[ 'transaction_id' ] ) ) $this->transaction = $data[ 'transaction_id' ];
    $payment_id = !empty( $data[ 'payment_id' ] ) ? $data[ 'payment_id' ] : ( isset( $data[ self::PAYMENT_ID ] ) ? $data[ self::PAYMENT_ID ] : null );

    // Keep only the gateway-returned fields, as they were returned; drop our own
    // bookkeeping and any credential keys so post() supplies the verification credentials.
    $params = array_intersect_key( wp_unslash( $_REQUEST ), $data );
    foreach ( [ 'transaction_id', 'payment_id', 'confirmation_code', 'status', 'description',
      'request', 'response', 'token', 'amount', 'engine', 'source', 'source_id', 'id',
      'op', '_spt', 'target', 'redirect_url', 'redirect_sig', 'retries', 'created', 'updated', 'Masof', 'PassP', 'KEY', 'action', 'What' ] as $k ) unset( $params[ $k ] );

    // A signature is required to validate anything.
    if ( empty( $params[ 'Sign' ] ) && empty( $params[ 'signature' ] ) ) return( false );

    // The signature only proves that a deal is genuine, not that it is the deal of this
    // transaction: another approved (or cheaper) one must not complete it.
    if ( !isset( $params[ self::PAYMENT_ID ], $params[ 'Amount' ] ) || !$payment_id || (string) $params[ self::PAYMENT_ID ] !== (string) $payment_id || !self::matches( $data, $params[ 'Amount' ] ) ) return( false );
    // YaadPay charges ILS ( 1 ) unless told otherwise, so that is what a missing Coin means.
    $currency = !empty( $data[ SimplePayment::CURRENCY ] ) ? $data[ SimplePayment::CURRENCY ] : $this->param( 'currency' );
    if ( (string) ( $params[ 'Coin' ] ?? 1 ) !== (string) ( $currency ? ( self::CURRENCIES[ $currency ] ?? '' ) : 1 ) ) return( false );

    $params[ 'action' ] = 'APISign';
    $params[ 'What' ] = 'VERIFY';
    if ( $apisign = $this->param( 'apisign' ) ) $params[ 'KEY' ] = $apisign;

    $status = $this->post( $this->api, $params );
    parse_str( $status, $status );

    $ccode = isset( $status[ 'CCode' ] ) && is_numeric( $status[ 'CCode' ] ) ? intval( $status[ 'CCode' ] ) : null;

    $this->save( [
      'payment_id' => $payment_id,
      'transaction_id' => $this->transaction,
      'url' => $this->api . '#APISign-VERIFY',
      'status' => null === $ccode ? 0 : $ccode,
      'description' => $ccode ? ( isset( self::MESSAGES[ $ccode ] ) ? self::MESSAGES[ $ccode ] : null ) : null,
      'request' => json_encode( $params ),
      'response' => json_encode( $status )
    ] );

    if ( 0 !== $ccode ) return( false );
    // The callback is authentic, but may well be that of a declined deal.
    if ( !isset( $params[ 'CCode' ] ) || !is_numeric( $params[ 'CCode' ] ) ) return( false );
    if ( $ccode = intval( $params[ 'CCode' ] ) ) throw new Exception( isset( self::MESSAGES[ $ccode ] ) ? self::MESSAGES[ $ccode ] : ( !empty( $params[ 'errMsg' ] ) ? $params[ 'errMsg' ] : 'ERROR_IN_TRANSACTION' ), $ccode );
    if ( empty( $params[ 'ACode' ] ) || !is_string( $params[ 'ACode' ] ) ) return( false );
    return( $this->confirmation_code = $params[ 'ACode' ] );
  }

  // Decide whether a callback may complete the payment. Always confirm the callback
  // with YaadPay server-side (APISign / VERIFY) and fail closed; an ACode YaadPay did not
  // confirm is never accepted as proof of payment. verify() uses the APISign key when set
  // and otherwise the API Key that the hosted-page flow already requires.
  protected function confirm( $params ) {
    return( $this->verify( $params ) );
  }

  public function status( $params ) {
    return( $this->confirm( $params ) );
    //if ( $params[ 'status' ] != 1 )
      //throw new Exception( isset( $params[ 'err' ] ) ? $params[ 'err' ][ 'message' ] : $params[ 'status' ], $params[ 'err' ][ 'id' ] );
      
    $token = null;
    if ( isset( $info[ 'cardToken' ] ) && $info[ 'cardToken' ] ) {
      $token = [
          'token' => $info[ 'cardToken' ],
          SimplePayment::CARD_OWNER => $info[ 'fullName' ],
          SimplePayment::CARD_EXPIRY_YEAR => substr( $info[ 'cardExp' ], 2 ),
          SimplePayment::CARD_EXPIRY_MONTH => substr( $info[ 'cardExp' ], 0, 2 ),
          'card_type' => $info[ 'cardType' ],
          'expiry' => $info[ 'cardExp' ],
          'brand' => $info[ 'cardBrand' ],
          'suffix' => $info[ 'cardSuffix' ],
      ];
    }
    $data = [
      'transaction_id' => $this->transaction,
      'payment_id' => $info[ 'customFields' ][ 'cField1' ],
      'url' => $_SERVER[ 'REQUEST_URI' ],
      'status' => isset( $params[ 'status' ] ) && $params[ 'status' ] ? $params[ 'status' ] : $params[ 'err' ][ 'id' ],
      'description' => isset( $params[ 'err' ] ) && isset( $params[ 'err' ][ 'message' ] ) ? $params[ 'err' ][ 'message' ] : null,
      'request' => json_encode( $_REQUEST ),
      'response' => null
    ];
    if ( $token ) $data[ 'token' ] = $token;
    $this->save( $data );

    $this->confirmation_code = $params[ 'status' ] == 1 ? $info[ 'asmachta' ] : null;

    switch( $info[ 'transactionTypeId' ] ) {
      case 1:
        $password = $this->param( 'subscriptions' );
        break;
      case 3:
        $password = $this->param( 'bit' );
        break;
      default:
        $password = $this->password;
    }
    $info[ 'pageCode' ] = $password;
    $status = $this->post( $this->api[ 'approveTransaction' ], $info ); 
    $status = json_decode( $status, true );
    $response = $status[ 'data' ];
    $this->save([
      'transaction_id' => $this->transaction,
      'payment_id' => $info[ 'customFields' ][ 'cField1' ],
      'url' => $this->api[ 'approveTransaction' ],
      'status' => isset( $status[ 'status' ] ) && $status[ 'status' ] ? $status[ 'status' ] : $status[ 'err' ][ 'id' ],
      'description' => isset( $status[ 'err' ] ) && isset( $status[ 'err' ][ 'message' ] ) ? $status[ 'err' ][ 'message' ] : null,
      'request' => json_encode( $info ),
      'response' => json_encode( $status ),
    ] );
    return( $this->confirmation_code );
  }

  public function post_process( $params ) {
    $payment_id = $params[ 'payment_id' ];
    $this->save( [
      'url' => ':post_process',
      'payment_id' => $payment_id,
      'status' => isset( $params[ 'CCode' ] ) && intval( $params[ 'CCode' ] ) ? intval( $params[ 'CCode' ] ) : false,
      'description' => isset( $params[ 'errMsg' ] ) ? $params[ 'errMsg' ] : ( isset( $params[ 'CCode' ], self::MESSAGES[ $params[ 'CCode' ] ] ) ? self::MESSAGES[ $params[ 'CCode' ] ] : null ),
      'request' => json_encode( $params ),
      'response' => json_encode( $params )
    ] );
    $this->confirmation_code = $this->confirm( $params );
    return( $this->confirmation_code );
  }

  public function pre_process( $params ) {
    if ( !empty( $params[ 'token' ] ) ) return( $this->charge( $params ) );
    /*if ( isset( $params[ 'payments' ] ) && $params[ 'payments' ] ) {
      if ( $params[ 'payments' ] == 'monthly' ) {
        $this->password = $this->param( 'subscriptions' );
        $method = 1;
      }
      if ( $params[ 'payments' ] == 'installments' ) {
        $payments = $this->param( 'installments_max' );
        $post[ 'maxPaymentNum' ] = $payments ? $payments : ( isset( $params[ 'installments' ] ) ? $params[ 'installments' ] : 12 );
        $payments = $this->param( 'installments_min' );
        if ( $payments != '' ) $post[ 'paymentNum' ] = $payments;
        $post[ 'paymentNum' ] = isset( $params[ 'installments' ] ) && $params[ 'installments' ] ? $params[ 'installments' ] : $this->param( 'installments_default' );
      }
    }*/
    //if ( isset( $params[ SimplePayment::METHOD ] ) && strtolower( $params[ SimplePayment::METHOD ] ) == 'bit' ) $method = 3;
    $post = [
      'action' => 'APISign',
      'What' => 'SIGN',
      'Sign' => 'True', // sign the return as well, see verify()
      'MoreData' => 'True', // return the Coin
      'Info' => $params[ SimplePayment::PRODUCT ],
      'Amount' => $params[ SimplePayment::AMOUNT ]
    ];
    $currency = isset( $params[ SimplePayment::CURRENCY ] ) && $params[ SimplePayment::CURRENCY ] ? $params[ SimplePayment::CURRENCY ] : $this->param( 'currency' );
    if ( $currency ) {
      if ( !isset( self::CURRENCIES[ $currency ] ) ) throw new Exception( 'CURRENCY_NOT_SUPPORTED_BY_ENGINE', 500 );
      $post[ 'Coin' ] = self::CURRENCIES[ $currency ];
    }

    // TODO: check payments && tokenize
//    if ( isset( $params[ 'tokenize' ] ) && $params[ 'tokenize' ] ) {
//      $post[ 'saveCardToken' ] = $params[ 'tokenize' ];
//    }

  //Order
    if ( isset( $params[ 'payment_id' ] ) && $params[ 'payment_id' ] ) $post[ self::PAYMENT_ID ] = $params[ 'payment_id' ];
    // Fild1, Fild2, Fild3

  // UTF8, UTF8out, , J5, MoreData
  // CC, CC2, cvv, Tmonth, Tyear
  // AuthNum , Postpone, Token, tOwner
  // sendemail, TashFirstPayment, Tash, tashType
  // PageLang

    if ( isset( $params[ SimplePayment::FULL_NAME ] ) && $params[ SimplePayment::FULL_NAME ] ) $post[ 'ClientName' ] = strpos( ' ', $params[ SimplePayment::FULL_NAME ] ) === false ? $params[ SimplePayment::FULL_NAME ] . ' .' : $params[ SimplePayment::FULL_NAME ];
    if ( isset( $params[ SimplePayment::FIRST_NAME ] ) && $params[ SimplePayment::FIRST_NAME ] ) $post[ 'ClientName' ] = $params[ SimplePayment::FIRST_NAME ];
    if ( isset( $params[ SimplePayment::LAST_NAME ] ) && $params[ SimplePayment::LAST_NAME ] ) $post[ 'ClientLName' ] = $params[ SimplePayment::LAST_NAME ];

    if ( isset( $params[ SimplePayment::CARD_OWNER_ID ] ) && $params[ SimplePayment::CARD_OWNER_ID ] ) $post[ 'UserId' ] = $params[ SimplePayment::CARD_OWNER_ID ]; // 000000000
    if ( isset( $params[ SimplePayment::MOBILE ] ) && $params[ SimplePayment::MOBILE ]) $post[ 'cell' ] = preg_replace( '/\D/', '', $params[ SimplePayment::MOBILE ] );
    if ( isset( $params[ SimplePayment::PHONE ] ) && $params[ SimplePayment::PHONE ]) $post[ 'phone' ] = preg_replace('/\D/', '', $params[ SimplePayment::PHONE ] );
    if ( isset( $params[ SimplePayment::EMAIL ] ) && $params[ SimplePayment::EMAIL ]) $post[ 'email' ] = $params[ SimplePayment::EMAIL ];
    //if ( isset( $params[ SimplePayment::COMPANY ] ) && $params[ SimplePayment::COMPANY ]) $post[ 'pageField[invoiceName]' ] = $params[ SimplePayment::COMPANY ];

    $status = $this->post( $this->api, $post ); 
 
    parse_str( $status, $status );
    $response = $status;
    $this->transaction = $this->transaction ? : self::uuid();

    $this->save( [
      'payment_id' => $params[ 'payment_id' ],
      'transaction_id' => $this->transaction,
      'url' => $this->api . '#APISign-SIGN',
      'status' => isset( $status[ 'CCode' ] ) && $status[ 'CCode' ] ? $status[ 'CCode' ] : 0,
      'description' => isset( $status[ 'CCode' ] ) && $status[ 'CCode' ] ? self::MESSAGES[ $status[ 'CCode' ] ] : null,
      'request' => json_encode( $post ),
      'response' => json_encode( $status )
    ] );
    
    if ( isset( $status[ 'CCode' ] ) && intval( $status[ 'CCode' ] ) ) {
      throw new Exception( self::MESSAGES[ $status[ 'CCode' ] ] , intval( $status[ 'CCode' ] ) );
    }
    return( $response );
  }

  function authorize( $params, $transaction_id = null ) {
    // TODO: finish the params values
    $this->transaction = $transaction_id;
    $params = [
      'pageCode' => $this->password,
      'transactionId' => '',
      'transactionToken' => '',
      'sum' => 0,
    ];
    $status = $this->post( $this->api[ 'settleSuspendedTransaction' ], $params );
    $status = json_decode( $status, true );
    $response = $status[ 'data' ];
    $this->save( [
      'transaction_id' => $this->transaction,
      'url' => $this->api[ 'settleSuspendedTransaction' ],
      'status' => isset( $status[ 'status' ] ) && $status[ 'status' ] ? $status[ 'status' ] : $status[ 'err' ][ 'id' ],
      'description' => isset( $status[ 'err' ] ) && isset( $status[ 'err' ][ 'message' ] ) ? $status[ 'err' ][ 'message' ] : null,
      'request' => json_encode( $post ),
      'response' => json_encode( $status )
    ] );
    return( $status[ 'status' ] == 1 );
  }

  
  // TODO: using soft

  public function recharge( $params ) {
    $this->transaction = self::uuid();
    return( $this->charge( $params ) ? $this->confirmation_code : false );
  }

  public function charge( $params, $refund = false ) {

    //https://yaadpay.docs.apiary.io/#introduction/soft-protocol-transaction-in-web-server/parameters-soft

    //https://icom.yaad.net/p/?
  /*
      action=soft&
      Masof=0010131918&
      PassP=yaad&

      CC=1315872608557940000&

      Coin=1&
      Info=test-api&
      Order=12345678910&
      city=netanya&
      street=levanon+3&
      zip=42361&
      J5=False&
      MoreData=True&
      Postpone=False&
      Pritim=True&
      SendHesh=True&
      heshDesc=%5B0~Item+1~1~8%5D%5B0~Item+2~2~1%5D&
      sendemail=True&
      UTF8=True&
      UTF8out=True&
      Fild1=freepram&
      Fild2=freepram&
      Fild3=freepram&
      Token=True
    // TODO: finish the params values
    $this->transaction = $transaction_id;
*/
    $this->transaction = $this->transaction ? : self::uuid();

    $post = [
      'action' => 'soft',
      'Info' => $params[ SimplePayment::PRODUCT ],
      'Amount' => $params[ SimplePayment::AMOUNT ],
      'sendemail' => 'False',
      'UTF8' => 'True',
      'UTF8out' => 'True',
      'MoreData' => 'True',
      'J5' => 'False', // J2
      'Postpone' => 'False'
      // CC2
      // cvv
      // tOwner
    ];

    if ( isset( $params[ SimplePayment::INSTALLMENTS ] ) && $params[ SimplePayment::INSTALLMENTS ] ) {
      $post[ 'Tash' ] = $params[ SimplePayment::INSTALLMENTS ];
      //$post[ 'tashType' ] = 1; // 1 - Regular, 6 -  Credit
      //$post[ 'TashFirstPayment' ] = '';
    }

    $currency = isset( $params[ SimplePayment::CURRENCY ] ) && $params[ SimplePayment::CURRENCY ] ? $params[ SimplePayment::CURRENCY ] : $this->param( 'currency' );
    if ( $currency ) {
      if ( $currency = self::CURRENCIES[ $currency ] ) $post[ 'Coin' ] = $currency;
      else throw new Exception( 'CURRENCY_NOT_SUPPORTED_BY_ENGINE', 500 );
    }

    if ( isset( $params[ SimplePayment::FULL_NAME ] ) && $params[ SimplePayment::FULL_NAME ] ) $post[ 'ClientName' ] = strpos( ' ', $params[ SimplePayment::FULL_NAME ] ) === false ? $params[ SimplePayment::FULL_NAME ] . ' .' : $params[ SimplePayment::FULL_NAME ];
    if ( isset( $params[ SimplePayment::FIRST_NAME ] ) && $params[ SimplePayment::FIRST_NAME ] ) $post[ 'ClientName' ] = $params[ SimplePayment::FIRST_NAME ];
    if ( isset( $params[ SimplePayment::LAST_NAME ] ) && $params[ SimplePayment::LAST_NAME ] ) $post[ 'ClientLName' ] = $params[ SimplePayment::LAST_NAME ];

    if ( isset( $params[ SimplePayment::CARD_OWNER_ID ] ) && $params[ SimplePayment::CARD_OWNER_ID ] ) $post[ 'UserId' ] = $params[ SimplePayment::CARD_OWNER_ID ]; // 000000000
    if ( isset( $params[ SimplePayment::MOBILE ] ) && $params[ SimplePayment::MOBILE ]) $post[ 'cell' ] = preg_replace( '/\D/', '', $params[ SimplePayment::MOBILE ] );
    if ( isset( $params[ SimplePayment::PHONE ] ) && $params[ SimplePayment::PHONE ]) $post[ 'phone' ] = preg_replace('/\D/', '', $params[ SimplePayment::PHONE ] );
    if ( isset( $params[ SimplePayment::EMAIL ] ) && $params[ SimplePayment::EMAIL ]) $post[ 'email' ] = $params[ SimplePayment::EMAIL ];

    if ( isset( $params[ SimplePayment::CARD_NUMBER ] ) ) $post[ 'CC' ] = $params[ SimplePayment::CARD_NUMBER ];
    if ( isset( $params[ SimplePayment::CARD_EXPIRY_YEAR ] ) ) $post[ 'Tyear' ] = $params[ SimplePayment::CARD_EXPIRY_YEAR ];
    if ( isset( $params[ SimplePayment::CARD_EXPIRY_MONTH ] ) ) $post[ 'Tmonth' ] = $params[ SimplePayment::CARD_EXPIRY_MONTH ];
    if ( isset( $params[ SimplePayment::CARD_OWNER_ID ] ) ) $post[ 'UserId' ] = $params[ SimplePayment::CARD_OWNER_ID ];
    if ( isset( $params[ 'reference' ] ) && $params[ 'reference' ]) $post[ 'AuthNum' ] = $params[ 'reference' ];

    // TODO: check payments && tokenize
    //    if ( isset( $params[ 'tokenize' ] ) && $params[ 'tokenize' ] ) {
    //      $post[ 'saveCardToken' ] = $params[ 'tokenize' ];
    //    }

    //Order
    if ( $payment_id = $this->payment_id( $params ) ) $post[ self::PAYMENT_ID ] = $payment_id;

    $token = $params[ 'token' ] ? ( is_array( $params[ 'token' ] )  ? $params[ 'token' ] : json_decode( $params[ 'token' ], true ) ) : null;
    if ( $token ) {
      $post[ 'Token' ] = 'True';
      if ( isset( $token[ SimplePayment::CARD_NUMBER ] ) ) $post[ 'CC' ] = isset( $token[ 'token' ] ) && $token[ 'token' ] ? $token[ 'token' ] :$token[ SimplePayment::CARD_NUMBER ];
      if ( isset( $token[ SimplePayment::CARD_EXPIRY_YEAR ] ) ) $post[ 'Tyear' ] = $token[ SimplePayment::CARD_EXPIRY_YEAR ];
      if ( isset( $token[ SimplePayment::CARD_EXPIRY_MONTH ] ) ) $post[ 'Tmonth' ] = $token[ SimplePayment::CARD_EXPIRY_MONTH ];
      if ( isset( $token[ SimplePayment::CARD_OWNER_ID ] ) ) $post[ 'UserId' ] = $token[ SimplePayment::CARD_OWNER_ID ];
      if ( isset( $token[ 'reference' ] ) ) $post[ 'AuthNum' ] = $token[ 'reference' ]; // SimplePayment::REFERENCE
    }

    $status = $this->post( $this->api, $post );   
    parse_str( $status, $status );
    $response = $status;

    $approved = isset( $status[ 'CCode' ] ) && $status[ 'CCode' ] === '0' && !empty( $status[ 'ACode' ] );
    if ( $approved ) $this->confirmation_code = $status[ 'ACode' ];
    $this->save( [
      'transaction_id' => $this->transaction,
      'url' => $this->api . '#soft',
      'status' => isset( $status[ 'CCode' ] ) && $status[ 'CCode' ] ? $status[ 'CCode' ] : 0,
      'description' => isset( $status[ 'CCode' ] ) && $status[ 'CCode' ] ? ( isset( self::MESSAGES[ $status[ 'CCode' ] ] ) ? self::MESSAGES[ $status[ 'CCode' ] ] : $status[ 'errMsg' ] ) : null,
      'request' => json_encode( $post ),
      'response' => json_encode( $status )
    ] );

    // Id=12852058&CCode=0&Amount=10&ACode=0012345&Fild1=freepram&Fild2=freepram&Fild3=freepram&Hesh=49&Bank=6&tashType=&Payments=2&noKPayments=1&nFirstPayment=5&firstPayment=5&TashFirstPayment=&UserId=203269535&Brand=2&Issuer=2&L4digit=0000&firstname=Israel&lastname=Israeli&info=test-api&street=levanon%203&city=netanya&zip=42361&cell=050555555555&email=testsoft%40yaad.net&Coin=1&Tmonth=04&Tyear=2020&CardName=%28%3F%3F%3F%3F%29%20Cal&errMsg= (0)
    return( $approved );
  }

}