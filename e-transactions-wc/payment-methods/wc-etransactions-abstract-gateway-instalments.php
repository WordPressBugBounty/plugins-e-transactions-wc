<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * E-Transactions - Payment Gateway class.
 *
 * Extended by individual payment gateways to handle payments.
 *
 * @class   WC_Etransactions_Abstract_Gateway_Instalments
 * @extends WC_Payment_Gateway
 */
abstract class WC_Etransactions_Abstract_Gateway_Instalments extends WC_Payment_Gateway {

	public $params;
    protected $account_credentials;
    protected $config_class;
    protected $payment_request_class;
    protected $signature_class;

    /**
     * The class constructor
     */
    public function __construct() {
        global $wp;

        $this->config_class             = new WC_Etransactions_Config();
        $this->payment_request_class    = new WC_Etransactions_Instalment_Payment_Request();
        $this->signature_class          = new WC_Etransactions_Signature();

        $this->account_credentials  = $this->config_class->get_account_credentials();
		$this->supports           	= array();

        $order_id	= isset($wp->query_vars) && is_array($wp->query_vars) && isset($wp->query_vars['order-received']) ? absint($wp->query_vars['order-received']) : 0;
		if ( !empty($order_id) && isset($_GET['key']) && !empty($_GET['key']) ) {

			$order_key	= wp_unslash($_GET['key']);
            $order		= wc_get_order($order_id);

			if ( $order && $order_id === $order->get_id() && hash_equals($order->get_order_key(), $order_key) && $order->needs_payment() && $order->get_payment_method() == $this->id ) {
                remove_action('get_header', 'wc_clear_cart_after_payment');
                remove_action('template_redirect', 'wc_clear_cart_after_payment', 20);
            }
		}

        $this->init_hooks();
    }

	/**
	 * Return the gateway's description.
	 *
	 * @return string
	 */
	public function get_description() {
		return $this->description;
	}

	/**
	 * Check if the gateway is available for use.
	 *
	 * The gateway is always registered (IPN, admin and order lookups must find it even
	 * without a loaded cart), so the configured minimum and maximum amounts are enforced
	 * here instead: WooCommerce evaluates availability when it lists the gateways offered
	 * for a cart or an order, i.e. once the amount to pay is known.
	 *
	 * @return bool
	 */
	public function is_available() {

		if ( ! parent::is_available() ) {
			return false;
		}

		// Same guard as the core max amount check: without a cart there is no amount to compare.
		if ( WC()->cart && ! $this->is_amount_within_bounds( (float) $this->get_order_total() ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Check an amount against the configured minimum and maximum amounts.
	 *
	 * @param float $total Amount to pay.
	 * @return bool
	 */
	private function is_amount_within_bounds( $total ) {

		// Stored as strings from settings, may be empty: anything non-numeric or 0 means no limit.
		$min_amount = isset( $this->params['min_amount'] ) ? (float) $this->params['min_amount'] : 0.0;
		$max_amount = isset( $this->params['max_amount'] ) ? (float) $this->params['max_amount'] : 0.0;

		return ! ( ( $min_amount > 0 && $total < $min_amount ) || ( $max_amount > 0 && $total > $max_amount ) );
	}

    /**
     * Process the payment
     */
    public function process_payment( $order_id ) {
        $order = wc_get_order( $order_id );

		// is_available() may have been evaluated against the session cart instead of this order
		// (e.g. Store API payment of an existing order), so the bounds are checked on the order itself.
		if ( $order && ! $this->is_amount_within_bounds( (float) $order->get_total() ) ) {

			wc_etransactions_add_log( __CLASS__ . ':' . __FUNCTION__ . ": order(" . $order_id . ") total(" . $order->get_total() . ") outside the configured amount bounds" );
			wc_add_notice( esc_html__( 'Invalid payment method.', 'wc-etransactions' ), 'error' );

			return array( 'result' => 'failure' );
		}

		$phone_number  = $order->get_billing_phone();

		$order->update_meta_data( wc_etransactions_add_prefix('wce_phone_number'), $phone_number );

        $message = esc_html__('Customer is redirected to E-Transactions payment page', 'wc-etransactions');
        $order->add_order_note( $message );

        $order->save();
    
        return array(
            'result' => 'success',
            'redirect' => $order->get_checkout_payment_url( true )
        );
    }

    /**
	 * Init hooks
	 */
	public function init_hooks() {
        add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
        add_action( 'woocommerce_api_' . strtolower(get_class($this)), array( $this, 'api_call' ) );
	}

    /**
     * Build and send the request to get the form data
     */
    public function receipt_page( $order_id ) {

        if ( !$this->config_class->get_envirenment() ) {
            $message = __CLASS__ . ':' . __FUNCTION__ . ": envirenment not exist.";
		    wc_etransactions_add_log( $message );
            return;
        }

        if (!$this->config_class->is_account_configured()) {
            $message = __CLASS__ . ':' . __FUNCTION__ . ": account not configured.";
		    wc_etransactions_add_log( $message );
            return;
        }
        
        $order = wc_get_order( $order_id );

        // The payment method is saved on the order before process_payment() runs, so the order-pay
        // page can reach this receipt even after a refusal: re-check the bounds before signing a request.
        if ( ! $order || ! $this->is_amount_within_bounds( (float) $order->get_total() ) ) {
            $message = __CLASS__ . ':' . __FUNCTION__ . ": order(" . $order_id . ") not payable: missing order or amount outside the configured bounds.";
            wc_etransactions_add_log( $message );
            echo $this->generate_error_message();
            return;
        }

        if ( !in_array( $order->get_currency(), WC_Etransactions_Config::RESTRICTED_CURRENCIES ) ) {
            $message = __CLASS__ . ':' . __FUNCTION__ . ": current currency not accepted.";
		    wc_etransactions_add_log( $message );
            return;
        }

        $this->payment_request_class->set_gateway_class( get_class( $this ) );
        $this->payment_request_class->set_gateway_params( $this->params );
        $this->payment_request_class->set_order( $order );
        $response   = $this->payment_request_class->send_request();
        $params     = $this->payment_request_class->get_params();

        if ( $response ) {

            echo $this->generate_payment_form( $order, $params );

        } else {

            echo $this->generate_error_message();
        }

    }

    /**
     * Handle the callback
     */
    public function api_call() {

        $action = isset($_GET['action']) ? sanitize_text_field($_GET['action']) : '';

        switch ( $action ) {
            case 'cancel':
                $this->payment_canceled();
            break;
            case 'failed':
                $this->payment_failed();
            break;
            case 'ipn':
                $this->on_ipn();
            break;
            case 'success':
                $this->payment_success();
            break;
        }

        die;
    }

    /**
     * Generate the payment form
     */
    private function generate_payment_form( $order, $params ) {
        ob_start();
            $url = $this->payment_request_class->get_form_action();
            ?>
                <form id="JS-WCE-form" method="post" action="<?php echo esc_url($url); ?>">
                    <p><?php echo esc_html__('You will be redirected to the E-Transactions payment page. If not, please use the button bellow.', 'wc-etransactions'); ?></p>

                    <?php foreach ($params as $name => $value) : ?>
                        <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
                    <?php endforeach; ?>

                    <center><button type="submit"><?php echo esc_html__('Continue...', 'wc-etransactions'); ?></button></center>
                </form>
            <?php
        $html_output = ob_get_clean();

        
        $html_output = wp_kses($html_output, $this->allowed_html_payment_form());
        
        // Ajouter le JavaScript non filtré
        $javascript = '<script type="text/javascript">
            window.addEventListener("DOMContentLoaded", function () {
                const inputs = document.getElementById("JS-WCE-form").getElementsByTagName("input");

                // Iterate over the form controls
                for (let i = 0; i < inputs.length; i++) {
                    $value = inputs[i].getAttribute("name");
                    if (!$value.includes("PBX")) {
                        document.getElementById("JS-WCE-form").removeChild(inputs[i]);
                    }
                }
                document.getElementById("JS-WCE-form").submit();
            });
        </script>';
        
        return $html_output . $javascript;
    }

	private function allowed_html_payment_form() {
		return array(
			'form'   => array(
				'id'     => array(),
				'method' => array(),
				'action' => array(),
			),
			'p'      => array(),
			'input'  => array(
				'type'  => array(),
				'name'  => array(),
				'value' => array(),
				'class' => array(),
			),
			'center' => array(),
			'button' => array(
				'type' => array(),
			),
			'iframe' => array(
				'id'    => array(),
				'src'   => array(),
				'style' => array(),
			),
		);
	}


	/**
     * Generate the error message
     */
    private function generate_error_message() {
        ob_start();
        ?>
            <form action="<?php echo esc_url(wc_get_checkout_url()); ?>" method="get">
                <center><button type="submit"><?php echo esc_html__('Back...', 'wc-etransactions'); ?></button></center>
            </form>
        <?php
        return ob_get_clean();
    }

    /**
     * Handle the payment canceled
     */
    private function payment_canceled() {

        $order_id   = isset($_GET['order']) ? sanitize_text_field($_GET['order']) : 0;
        $message    = __CLASS__ . ':' . __FUNCTION__ . ": payment canceled for order(" . $order_id . ")";
        wc_etransactions_add_log($message);

        wp_safe_redirect( wc_get_checkout_url() );
        exit;
    }

    /**
     * Handle the payment failed
     */
    private function payment_failed() {

        $order_id   = isset($_GET['order']) ? sanitize_text_field($_GET['order']) : 0;
        $message    = __CLASS__ . ':' . __FUNCTION__ . ": payment failed for order(" . $order_id . ")";
        wc_etransactions_add_log($message);

        wp_safe_redirect( wc_get_checkout_url() );
        exit;
    }

    /**
     * Handle the ipn
     */
    private function on_ipn() {

        $order_id = isset($_GET['order']) ? sanitize_text_field($_GET['order']) : 0;
        $order    = wc_get_order( $order_id );

        if ( !is_object($order) ) {

            $message = __CLASS__ . ':' . __FUNCTION__ . ": order(" . $order_id . ") not exist.";
            wc_etransactions_add_log( $message );
            exit;
        }

        $values = $_POST;

        if (isset($values['wc-api'])) {
            unset($values['wc-api']);
        }
        if (isset($values['page_id'])) {
            unset($values['page_id']);
        }
        if (isset($values['action'])) {
            unset($values['action']);
        }
        if (isset($values['order'])) {
            unset($values['order']);
        }
        if (isset($values['gateway_id'])) {
            unset($values['gateway_id']);
        }
        if (isset($values['partial'])) {
            unset($values['partial']);
        }

        $passed = $this->signature_class->verify_signature( $values, true );
        if ( !$passed ) {

            $message = __CLASS__ . ':' . __FUNCTION__ . ": signature not match for order(" . $order_id . ")";
            wc_etransactions_add_log( $message );
            exit;
        }

        $params = $this->config_class->get_params($_POST);
        wc_etransactions_add_log(json_encode($params));
        if ( empty($params) ) {

            $message = __CLASS__ . ':' . __FUNCTION__ . ": empty params for order(" . $order_id . ")";
            wc_etransactions_add_log( $message );
            exit;
        }

        if ( $params['error'] !== '00000' ) {

            $message = __CLASS__ . ':' . __FUNCTION__ . ": payment failed for order(" . $order_id . "), error code: " . $params['error'];
            wc_etransactions_add_log( $message );
            exit;
        }

        // Security: bind the signed payload to the target order. The order is loaded from the
        // unsigned $_GET['order'], so the signed reference must match this order to prevent an
        // IPN from being replayed against another order. (Amount is not checked here because the
        // instalment/x3 flow legitimately sends partial amounts.)
        $signed_order_id = wc_etransactions_reference_order_id( $params['reference'] ?? '' );
        if ( $signed_order_id !== (int) $order->get_id() ) {

            $message = __CLASS__ . ':' . __FUNCTION__ . ": reference mismatch for order(" . $order_id . "), signed reference: " . ( $params['reference'] ?? '' );
            wc_etransactions_add_log( $message, 'error' );
            exit;
        }

        $this->set_order_data( $order, $params );
        $this->set_order_account( $order );
        $this->set_order_transactions( $order, $params );
        $this->set_order_deadlines( $order, $params );

        $message = esc_html__('Payment was authorized and captured by E-Transactions.', 'wc-etransactions');
        $order->add_order_note( $message );

        $order->payment_complete( $params['transaction'] );

        $order->save();
        exit;
    }

    /**
     * Handle the payment success
     */
    private function payment_success() {

        $order_id = isset($_GET['order']) ? sanitize_text_field($_GET['order']) : 0;
        $order    = wc_get_order( $order_id );

        if ( !is_object($order) ) {

			wc_add_notice( esc_html__( 'Payment error: Please try again', 'wc-etransactions' ), 'error' );

            $message = __CLASS__ . ':' . __FUNCTION__ . ": order(" . $order_id . ") not exist.";
            wc_etransactions_add_log( $message );

            wp_safe_redirect( wc_get_checkout_url() );
            exit;
        }

        $passed = $this->signature_class->verify_signature( $_GET, true );
        if ( !$passed ) {
                
            wc_add_notice( esc_html__( 'Payment error: Please try again', 'wc-etransactions' ), 'error' );

            $message = __CLASS__ . ':' . __FUNCTION__ . ": signature not match for order(" . $order_id . ")";
            wc_etransactions_add_log( $message );

            wp_safe_redirect( wc_get_checkout_url() );
            exit;
        }

        $params = $this->config_class->get_params($_GET);
        if ( empty($params) ) {
                
            wc_add_notice( esc_html__( 'Payment error: Please try again', 'wc-etransactions' ), 'error' );

            $message = __CLASS__ . ':' . __FUNCTION__ . ": empty params for order(" . $order_id . ")";
            wc_etransactions_add_log( $message );

            wp_safe_redirect( wc_get_checkout_url() );
            exit;
        }

        if ( $params['error'] !== '00000' ) {

            wc_add_notice( esc_html__( 'Payment error: Please try again', 'wc-etransactions' ), 'error' );

            $message = __CLASS__ . ':' . __FUNCTION__ . ": payment failed for order(" . $order_id . "), error code: " . $params['e'];
            wc_etransactions_add_log( $message );

            wp_safe_redirect( wc_get_checkout_url() );
            exit;
        }

        $message = esc_html__('Customer is back from E-Transactions payment page.', 'wc-etransactions');
        $order->add_order_note( $message );

        WC()->cart->empty_cart();
		wp_redirect( $order->get_checkout_order_received_url() );
        exit;
    }

    /**
     * Set the data to order
     */
    private function set_order_data( $order, $params ) {

        $order_data = $order->get_meta( 'wc-etransactions-data', true );

        if ( !is_array($order_data) ) {
            $order_data = array();
        }

        $order_data[] = $params;
        
        $order->update_meta_data( 'wc-etransactions-data', $order_data );
    }

    /**
     * Set the account to order
     */
    private function set_order_account( $order ) {

        $account = array(
            'account_environment'       => $this->config_class->get_envirenment(),
            'account_contract_access'   => wc_etransactions_get_option('account_contract_access'),
        );

        $order->update_meta_data( 'wc-etransactions-account', $account );
    }

    /**
     * Set the transactions to order
     */
    private function set_order_transactions( $order, $params ) {

        $transactions = $order->get_meta( 'wc-etransactions-transactions', true );

        if ( !is_array($transactions) ) {
            $transactions = array();
        }

        $transaction    = array();
        $total_paid     = $params['amount'] / 100;
        $guarantee_3ds  = $params['3dsWarranty'] == 'O' ? 1 : 0;


        $transaction['id_order']        = $params['order'];
        $transaction['amount']          = $total_paid;
        $transaction['numappel']        = $params['call'];
        $transaction['guarantee_3ds']   = $guarantee_3ds;
        $transaction['card_type']       = $params['cardType'];
        $transaction['ipn']             = '00000';
        $transaction['amount_captured'] = $total_paid;
        $transaction['auth_numtrans']   = null;
        $transaction['numtrans']        = $params['transaction'];
        $transaction['captured']        = 1;

        if ( ! empty( $transaction ) ) {
            $transactions[] = $transaction;
        }

        $order->update_meta_data( 'wc-etransactions-transactions', $transactions );
    }

    /**
     * Set the deadlines to order
     */
    private function set_order_deadlines( $order, $params ) {

        $deadlines = $order->get_meta( 'wc-etransactions-deadlines', true );

        if ( !is_array($deadlines) ) {
            $deadlines = array();
        }

        $instalments            = wc_etransactions_get_instalments();
        $instalment_settings    = wc_etransactions_get_option('instalment_settings');
        $instalment_key         = $params['partial'] - 2;
        $default_data           = $instalments[$instalment_key] ?? array();
        $instalment_data_in_db  = $instalment_settings[$instalment_key] ?? array();
        $partial_payments       = $default_data['partialPayments'];
        $percents               = isset($instalment_data_in_db['percents']) ? $instalment_data_in_db['percents'] : $default_data['percents'];
        $days_between_payments  = isset($instalment_data_in_db['daysBetweenPayments']) ? $instalment_data_in_db['daysBetweenPayments'] : $default_data['daysBetweenPayments'];

        if ( empty( $deadlines ) ) {

            for ( $i = 0; $i < $partial_payments; $i++ ) {
                $amount         = round($order->get_total() * ($percents[$i] / 100), 2);
                $deadlines[]    = array(
                    'id_order'          => $order->get_id(),
                    'amount'            => $amount,
                    'captured'          => $i == 0 ? 1 : 0,
                    'canceled'          => 0,
                    'date_intended'     => $i == 0 ? wp_date('d-m-y') : wp_date( 'd-m-y', strtotime('+' . ($days_between_payments * $i) . ' day' ) ),
                    'date_execution'    => $i == 0 ? wp_date('Y-m-d H:i:s') : '',
                    'transaction'       => $params['transaction'],
                );
                if($i == 0) {
                    $message = esc_html__('Payment was authorized and captured by E-Transactions.', 'wc-etransactions');
                    $order->add_order_note( $message );
                }
            }

        } else {

            if ( $params['error'] == '00000' ) {
                
                $params_amount = $params['amount'] / 100;
                foreach ( $deadlines as $key =>&$deadline ) {

                    if ( $params_amount == $deadline['amount'] && $deadline['captured'] == 0 ) {
                        $deadline['captured']       = 1;
                        $deadline['date_execution'] = wp_date('Y-m-d H:i:s');
                        $message = esc_html__('Second payment was captured by E-Transactions.', 'wc-etransactions');
                        if($key == 2){
                            $message = esc_html__('Third payment was captured by E-Transactions.', 'wc-etransactions');
                        }
                        $order->add_order_note( $message );
                        break;
                    }
                }

            } else {

                foreach ( $deadlines as &$deadline ) {
                    $deadline['canceled']       = 1;
                    $deadline['date_execution'] = wp_date('Y-m-d H:i:s');
                }
            }
        }
        
        $order->update_meta_data( 'wc-etransactions-deadlines', $deadlines );
    }

}
