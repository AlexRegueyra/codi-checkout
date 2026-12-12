<?php

if (!defined('ABSPATH')) {
    exit;
}

class WC_Gateway_CoDi extends WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id = 'codi';
        $this->method_title = 'CoDi (Pey)';
        $this->method_description = __('Charge with a CoDi QR: the customer pays from their banking app and the order confirms itself. No card fees.', 'codi-checkout');
        $this->has_fields = false;

        $this->init_form_fields();
        $this->init_settings();

        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_thankyou_' . $this->id, [$this, 'thankyou_page']);
        add_action('woocommerce_view_order', [$this, 'view_order_page']);
    }

    public function init_form_fields()
    {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable', 'codi-checkout'),
                'type' => 'checkbox',
                'label' => __('Accept CoDi payments', 'codi-checkout'),
                'default' => 'yes',
            ],
            'title' => [
                'title' => __('Title', 'codi-checkout'),
                'type' => 'text',
                'default' => __('Pay with CoDi (transfer from your bank)', 'codi-checkout'),
            ],
            'description' => [
                'title' => __('Description', 'codi-checkout'),
                'type' => 'textarea',
                'default' => __('After you confirm you will see a QR code. Scan it with your banking app and your order is confirmed in seconds.', 'codi-checkout'),
            ],
            'backend_url' => [
                'title' => __('Backend URL', 'codi-checkout'),
                'type' => 'text',
                'description' => __('The ApiUrl printed by `cdk deploy`.', 'codi-checkout'),
            ],
            'store_key' => [
                'title' => __('Store key', 'codi-checkout'),
                'type' => 'password',
                // Kept apart from these settings and never sent back to the browser: see codi_checkout_store_key().
                'description' => codi_checkout_store_key() !== ''
                    ? __('Saved. It is never shown again; leave this empty to keep it, or type a new one to replace it. If you change the backend URL, enter the key again.', 'codi-checkout')
                    : __('The value stored in /codi-checkout/store-key.', 'codi-checkout'),
                'placeholder' => codi_checkout_store_key() !== '' ? '••••••••••••' : '',
                'custom_attributes' => ['autocomplete' => 'new-password'],
            ],
            'test_connection' => [
                'title' => __('Connection', 'codi-checkout'),
                'type' => 'codi_test',
            ],
            'options_title' => [
                'title' => __('Payment options', 'codi-checkout'),
                'type' => 'title',
            ],
            'expiration_minutes' => [
                'title' => __('Minutes to pay', 'codi-checkout'),
                'type' => 'number',
                'default' => '15',
                'custom_attributes' => ['min' => 6, 'max' => 60, 'step' => 1],
                'description' => __('How long each QR or payment request stays valid (6 to 60).', 'codi-checkout'),
            ],
            'bank_account_id' => [
                'title' => __('Destination account (optional)', 'codi-checkout'),
                'type' => 'text',
                'description' => __('Provider ID of the bank account that receives the money. Empty: the account linked to the API key.', 'codi-checkout'),
            ],
            'max_parts' => [
                'title' => __('Max people when splitting', 'codi-checkout'),
                'type' => 'number',
                'default' => '10',
                'custom_attributes' => ['min' => 2, 'max' => 10, 'step' => 1],
                'description' => __('Customers can split the bill among up to this many people (2 to 10).', 'codi-checkout'),
            ],
        ];
    }

    public function is_available()
    {
        return parent::is_available()
            && get_woocommerce_currency() === 'MXN'
            && $this->get_option('backend_url')
            && codi_checkout_store_key() !== '';
    }

    /** Per-store options sent with every request; the backend clamps them to safe ranges. */
    public function store_options()
    {
        return [
            'expiresIn' => max(6, min(60, (int) $this->get_option('expiration_minutes', 15))) * 60,
            'account' => trim((string) $this->get_option('bank_account_id', '')),
            'maxParts' => max(2, min(10, (int) $this->get_option('max_parts', 10))),
        ];
    }

    /** Renders the "Test connection" row in the settings screen. */
    public function generate_codi_test_html($key, $data)
    {
        ob_start(); ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title']); ?></th>
            <td class="forminp">
                <button type="button" class="button" id="codi-test-connection"
                        data-nonce="<?php echo esc_attr(wp_create_nonce('codi_test')); ?>">
                    <?php esc_html_e('Test connection', 'codi-checkout'); ?>
                </button>
                <span id="codi-test-result" style="margin-left:.75em"></span>
                <p class="description"><?php esc_html_e('Save your changes first, then test.', 'codi-checkout'); ?></p>
                <script>
                document.getElementById('codi-test-connection').addEventListener('click', function () {
                    var out = document.getElementById('codi-test-result');
                    out.textContent = '…';
                    fetch(ajaxurl + '?action=codi_test_connection&_wpnonce=' + this.dataset.nonce, { credentials: 'same-origin' })
                        .then(function (r) { return r.json(); })
                        .then(function (r) { out.textContent = r.data.message; out.style.color = r.success ? '#008a20' : '#b32d2e'; })
                        .catch(function () { out.textContent = '✗'; });
                });
                </script>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** Calls the backend health check. Returns [ok, message]. */
    public function test_connection()
    {
        if (!$this->get_option('backend_url') || codi_checkout_store_key() === '') {
            return [false, __('Fill in the backend URL and the store key, then save.', 'codi-checkout')];
        }
        try {
            $h = $this->api('GET', '/health');
        } catch (Exception $e) {
            /* translators: %s: error message from the backend or the HTTP client. */
            return [false, sprintf(__('✗ Could not connect: %s', 'codi-checkout'), codi_checkout_error_text($e))];
        }
        if (empty($h['ok'])) {
            /* translators: %s: payment provider error or provider name. */
            return [false, sprintf(__('✗ Backend reached, but the payment provider is not configured (%s).', 'codi-checkout'), $h['error'] ?? ($h['provider'] ?? '?'))];
        }
        /* translators: %s: payment provider name, e.g. "pey". */
        return [true, sprintf(__('✓ Connected. Payment provider: %s', 'codi-checkout'), $h['provider'])];
    }

    private function api($method, $path, $body = null)
    {
        $args = [
            'method' => $method,
            'timeout' => 25,
            'headers' => [
                'x-store-key' => codi_checkout_store_key(),
                'Content-Type' => 'application/json',
            ],
        ];
        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }
        $res = wp_remote_request(untrailingslashit($this->get_option('backend_url')) . $path, $args);
        if (is_wp_error($res)) {
            throw new Exception(esc_html($this->connection_error($res->get_error_message())));
        }
        $code = wp_remote_retrieve_response_code($res);
        $data = json_decode(wp_remote_retrieve_body($res), true);
        if ($code >= 300) {
            $error = $data['error'] ?? "HTTP $code";
            // 4xx explain what the customer can fix (e.g. a phone without CoDi); the rest is internal.
            $internal = $code >= 500 || in_array($code, [401, 403], true);
            throw new Exception(esc_html($internal ? $this->connection_error($error) : $error), (int) $code);
        }
        return $data;
    }

    /** Technical errors (they can include the backend address) go to the log and to the store's staff only. */
    private function connection_error($detail)
    {
        wc_get_logger()->error($detail, ['source' => 'codi-checkout']);
        return current_user_can('manage_woocommerce')
            ? $detail
            : __('We could not reach the payment service. Please try again in a moment.', 'codi-checkout');
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);
        try {
            // Coming back to an order that already has a CoDi request (e.g. "Pay" from My account):
            // reuse it while it is valid or already received money, so nobody gets charged twice.
            if (!$this->reusable_charge($order)) {
                $this->create_charge($order);
                $this->send_payment_link($order);
            }
        } catch (Exception $e) {
            wc_add_notice(__('We could not create your CoDi QR:', 'codi-checkout') . ' ' . $e->getMessage(), 'error');
            return ['result' => 'failure'];
        }
        $order->update_status('pending', __('CoDi QR created, waiting for payment.', 'codi-checkout'));

        if (WC()->cart) {
            WC()->cart->empty_cart();
        }

        return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
    }

    /** True when the order's current charge should be shown again instead of creating a new one. */
    private function reusable_charge($order)
    {
        $charge_id = $order->get_meta('_codi_charge_id');
        if (!$charge_id) {
            return false;
        }
        if ((int) $order->get_meta('_codi_expires_at') > time()) {
            return true;
        }
        try {
            $current = $this->api('GET', '/charges/' . rawurlencode($charge_id));
        } catch (Exception $e) {
            if ($e->getCode() === 404) {
                return false; // the backend deletes old charges after 90 days
            }
            throw $e;
        }
        return $current['status'] !== 'PENDING' || (float) $current['paidTotal'] > 0;
    }

    /** Email the customer the link back to their QR page (once per order), in case they leave it. */
    public function send_payment_link($order)
    {
        $to = $order->get_billing_email();
        if (!$to || $order->get_meta('_codi_link_sent') || !function_exists('WC')) {
            return;
        }
        $mailer = WC()->mailer();
        /* translators: %s: order number */
        $subject = sprintf(__('Your CoDi payment for order #%s', 'codi-checkout'), $order->get_order_number());
        $url = esc_url($order->get_checkout_order_received_url());
        $body = '<p>' . esc_html__('Your order is waiting for payment. If you closed the page, open this link to see your CoDi QR again (or split the bill):', 'codi-checkout') . '</p>'
            . '<p><a href="' . $url . '" style="font-weight:bold">' . esc_html__('Go to my payment', 'codi-checkout') . '</a></p>'
            . '<p>' . esc_html__('If the code expired, you can generate a new one from that page. If you already paid, ignore this email: we will confirm your order automatically.', 'codi-checkout') . '</p>';
        $mailer->send($to, $subject, $mailer->wrap_message(__('Pay with CoDi', 'codi-checkout'), $body));
        $order->update_meta_data('_codi_link_sent', time());
        $order->save();
    }

    /** Create a backend charge (one Pey QR) for the order's total and store it on the order. */
    private function create_charge($order)
    {
        $charge = $this->api('POST', '/charges', $this->store_options() + [
            'orderId' => (string) $order->get_id(),
            'amount' => (float) $order->get_total(),
            /* translators: %s: order number (sent to the bank, max 40 chars) */
            'concept' => sprintf(__('Order %s', 'codi-checkout'), $order->get_order_number()),
        ]);
        $order->update_meta_data('_codi_charge_id', $charge['chargeId']);
        $order->update_meta_data('_codi_amount', (string) $order->get_total());
        $order->update_meta_data('_codi_qr_image', $charge['qrImage'] ?? '');
        $order->update_meta_data('_codi_expires_at', $charge['expiresAt']);
        $order->delete_meta_data('_codi_parts');
        $order->save();
        return $charge;
    }

    /** The order's total is no longer what its QR codes charge (the store edited the order). */
    private function total_changed($order)
    {
        $charged = $order->get_meta('_codi_amount');
        return $charged !== '' && abs((float) $charged - (float) $order->get_total()) > 0.004;
    }

    /** Issue a fresh QR for an unpaid order whose codes expired. Refuses if any money arrived. */
    public function renew_charge($order)
    {
        if (!$order->has_status(['pending', 'failed']) || $order->get_payment_method() !== $this->id) {
            throw new Exception(esc_html__('This order no longer needs payment.', 'codi-checkout'));
        }
        if ((int) $order->get_meta('_codi_expires_at') > time()) {
            throw new Exception(esc_html__('Your code is still valid.', 'codi-checkout'));
        }
        if ($order->get_meta('_codi_parts') && !$this->total_changed($order)) {
            // Split bill: keep who already paid, new QR codes only for the rest.
            $res = $this->api('POST', '/charges/' . rawurlencode($order->get_meta('_codi_charge_id')) . '/renew-parts', $this->store_options());
            $order->update_meta_data('_codi_parts', $res['parts']);
            $order->update_meta_data('_codi_expires_at', time() + $this->store_options()['expiresIn']);
            $order->add_order_note(__('The split codes expired; the customer generated new QR codes for the people who had not paid.', 'codi-checkout'));
            $order->save();
            return true;
        }
        $current = $this->api('GET', '/charges/' . rawurlencode($order->get_meta('_codi_charge_id')));
        if ($current['status'] !== 'PENDING' || (float) $current['paidTotal'] > 0) {
            throw new Exception(esc_html__('This order already received payments; please contact the store.', 'codi-checkout'));
        }
        $this->create_charge($order);
        $order->add_order_note(__('The customer generated a new CoDi QR (the previous one expired).', 'codi-checkout'));
        return true;
    }

    /** Split the order's charge into N parts (QR each, or a CoDi push to a phone). */
    public function split_order($order, $parts, $phones)
    {
        if ($order->is_paid() || !$order->has_status('pending')) {
            throw new Exception(esc_html__('This order can no longer be split.', 'codi-checkout'));
        }
        if ($this->total_changed($order)) {
            throw new Exception(esc_html__('The store changed the total of this order. When the current code expires you can generate a new one with the right amount.', 'codi-checkout'));
        }
        $resplit = (bool) $order->get_meta('_codi_parts');
        $charge_id = $order->get_meta('_codi_charge_id');
        try {
            $res = $this->api('POST', '/charges/' . rawurlencode($charge_id) . '/split', $this->store_options() + [
                'parts' => (int) $parts,
                'phones' => array_values($phones),
            ]);
        } catch (Exception $e) {
            if (str_contains($e->getMessage(), 'too many splits')) {
                throw new Exception(esc_html__('The bill was already split several times. Pay with the current codes, or contact the store.', 'codi-checkout'));
            }
            if (str_contains($e->getMessage(), 'can no longer be split')) {
                throw new Exception(esc_html__('Someone already paid, so the split can no longer change.', 'codi-checkout'));
            }
            throw $e;
        }
        $order->update_meta_data('_codi_parts', $res['parts']);
        $order->update_meta_data('_codi_expires_at', time() + $this->store_options()['expiresIn']);
        $order->add_order_note($resplit
            /* translators: %d: number of people */
            ? sprintf(__('The customer changed the split to %d parts. Earlier requests stay valid at the bank until they expire; if one is paid anyway, the extra amount will be flagged for refund here.', 'codi-checkout'), count($res['parts']))
            /* translators: %d: number of people */
            : sprintf(__('The customer split the payment into %d parts.', 'codi-checkout'), count($res['parts'])));
        $order->save();
        return $res['parts'];
    }

    /** Raw charge from the backend (admin order screen). */
    public function fetch_charge($order)
    {
        $charge_id = $order->get_meta('_codi_charge_id');
        return $charge_id ? $this->api('GET', '/charges/' . rawurlencode($charge_id)) : null;
    }

    /** Ask the backend for the charge status and complete the order when paid. */
    public function sync_order($order, $check_paid = false)
    {
        if ($order->is_paid() && !$check_paid) {
            return ['status' => 'PAID'];
        }
        $charge_id = $order->get_meta('_codi_charge_id');
        if (!$charge_id) {
            return ['status' => 'UNKNOWN'];
        }
        try {
            $charge = $this->api('GET', '/charges/' . rawurlencode($charge_id));
        } catch (Exception $e) {
            return ['status' => 'ERROR', 'message' => codi_checkout_error_text($e)];
        }
        $this->note_refunds($order, $charge['refunds'] ?? []);
        if ($charge['status'] === 'PAID') {
            // The browser poll and the cron sweep can race: re-read and complete only once.
            $fresh = wc_get_order($order->get_id());
            if ($fresh->has_status('cancelled')) {
                // Paid after the customer cancelled (the bank accepted it before the QR expired):
                // keep the money and the sale, and tell the store.
                $fresh->update_status('pending', __('CoDi payment arrived after the order was cancelled; reopening it.', 'codi-checkout'));
            }
            if (!$fresh->is_paid() && (float) $charge['paidTotal'] < (float) $fresh->get_total() - 0.004) {
                $this->hold_underpaid($fresh, (float) $charge['paidTotal']);
                return ['status' => 'REVIEW'];
            }
            if (!$fresh->is_paid()) {
                $tx = end($charge['transactions']);
                $fresh->payment_complete($tx['transactionId'] ?? '');
                /* translators: %s: amount in MXN */
                $fresh->add_order_note(sprintf(__('CoDi payment received: $%s MXN.', 'codi-checkout'), number_format((float) $charge['paidTotal'], 2)));
            }
        }
        return [
            'status' => $charge['status'],
            'paidTotal' => $charge['paidTotal'],
            'amount' => $charge['amount'],
            'parts' => array_map(fn($p) => ['part' => $p['part'], 'paid' => !empty($p['paid'])], $charge['parts'] ?? []),
        ];
    }

    /** The order's total went up after its QR was created: keep the money, but don't ship until the store decides. */
    private function hold_underpaid($order, $paid)
    {
        if (!$order->has_status(['pending', 'failed'])) {
            return; // already on hold, or the store moved it somewhere else
        }
        $order->update_meta_data('_codi_underpaid', (string) $paid);
        $order->update_status('on-hold', sprintf(
            /* translators: 1: amount received, 2: order total */
            __('⚠️ CoDi payment received for $%1$s MXN, but the order total is $%2$s MXN (it changed after the QR was created). Collect the difference or adjust the order before shipping.', 'codi-checkout'),
            number_format($paid, 2), number_format((float) $order->get_total(), 2)));
    }

    /**
     * The provider can't refund through its API, so when an order is over-paid (an old request
     * paid after re-splitting, a share paid twice…) tell the store exactly what to send back.
     */
    private function note_refunds($order, $refunds)
    {
        $done = (int) $order->get_meta('_codi_refunds_noted');
        if (count($refunds) <= $done) {
            return;
        }
        foreach (array_slice($refunds, $done) as $r) {
            $line = codi_checkout_refund_line($r);
            /* translators: %s: amount, account and bank to refund */
            $order->add_order_note(sprintf(__('⚠️ Over-payment received. Refund %s by SPEI from your bank.', 'codi-checkout'), $line));
            if (function_exists('WC')) {
                $mailer = WC()->mailer();
                /* translators: %s: order number */
                $subject = sprintf(__('Order #%s received more than its total: refund needed', 'codi-checkout'), $order->get_order_number());
                $body = '<p>' . sprintf(
                    /* translators: 1: order number, 2: amount, account and bank to refund */
                    esc_html__('Order #%1$s was paid more than once (for example, someone paid an old QR after the bill was split again). Please refund %2$s by SPEI from your bank.', 'codi-checkout'),
                    esc_html($order->get_order_number()), '<strong>' . esc_html($line) . '</strong>'
                ) . '</p><p><a href="' . esc_url($order->get_edit_order_url()) . '">' . esc_html__('View order', 'codi-checkout') . '</a></p>';
                $mailer->send(get_option('admin_email'), $subject, $mailer->wrap_message(__('Refund needed', 'codi-checkout'), $body));
            }
        }
        $order->update_meta_data('_codi_refunds_noted', count($refunds));
        $order->save();
    }

    public function thankyou_page($order_id)
    {
        $this->render_qr(wc_get_order($order_id));
    }

    public function view_order_page($order_id)
    {
        $order = wc_get_order($order_id);
        if ($order && $order->get_payment_method() === $this->id) {
            $this->render_qr($order);
        }
    }

    private function render_qr($order)
    {
        if (!$order || $order->is_paid() || $order->has_status('cancelled')) {
            return;
        }
        if ($order->has_status('on-hold') && $order->get_meta('_codi_underpaid')) {
            echo '<section class="codi-box" id="codi-box"><h2>' . esc_html__('Pay with CoDi', 'codi-checkout') . '</h2><p class="codi-status">'
                . esc_html__('We received your payment, but it does not match the current total of the order. The store will contact you.', 'codi-checkout') . '</p></section>';
            return;
        }
        $changed = $this->total_changed($order);
        $img = $order->get_meta('_codi_qr_image');
        $parts = $order->get_meta('_codi_parts');
        $total = (float) $order->get_total();
        wp_enqueue_style('codi-checkout', CODI_CHECKOUT_URL . 'assets/codi.css', [], CODI_CHECKOUT_VERSION);
        wp_enqueue_script('codi-checkout', CODI_CHECKOUT_URL . 'assets/codi.js', ['wp-i18n'], CODI_CHECKOUT_VERSION, true);
        wp_set_script_translations('codi-checkout', 'codi-checkout', plugin_dir_path(__DIR__) . 'languages');
        wp_localize_script('codi-checkout', 'CODI', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'orderId' => $order->get_id(),
            'key' => $order->get_order_key(),
            'total' => $total,
            'expiresAt' => (int) $order->get_meta('_codi_expires_at'),
        ]);
        ?>
        <section class="codi-box" id="codi-box">
            <h2><?php esc_html_e('Pay with CoDi', 'codi-checkout'); ?></h2>
            <p class="codi-amount">$<?php echo esc_html(number_format($total, 2)); ?> MXN</p>

            <?php if ($changed) : ?>
                <p class="codi-status" id="codi-status" aria-live="polite"><?php esc_html_e('The store changed the total of this order. When the current code expires you can generate a new one with the right amount.', 'codi-checkout'); ?></p>
            <?php elseif ($parts) : ?>
                <div class="codi-progress" aria-hidden="true"><span id="codi-bar"></span></div>
                <p class="codi-status" id="codi-status" aria-live="polite"><?php esc_html_e('Waiting for payments…', 'codi-checkout'); ?></p>
                <div class="codi-parts">
                    <?php foreach ($parts as $p) : ?>
                        <div class="codi-part<?php echo !empty($p['paid']) ? ' is-paid' : ''; ?>" data-part="<?php echo esc_attr($p['part']); ?>">
                            <p class="codi-part-title"><?php /* translators: %d: person number */ echo esc_html(sprintf(__('Person %d', 'codi-checkout'), $p['part'])); ?></p>
                            <p class="codi-part-amount">$<?php echo esc_html(number_format((float) $p['amount'], 2)); ?></p>
                            <?php if (!empty($p['pushExpired']) && empty($p['paid'])) : ?>
                                <p class="codi-push-error">⏱️ <?php /* translators: %s: last 4 digits of the phone */ echo wp_kses(sprintf(__('The request to the phone ending in <strong>%s</strong> expired. Pay with this QR instead.', 'codi-checkout'), esc_html($p['phoneLast4'] ?? '')), ['strong' => []]); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($p['pushError'])) : ?>
                                <p class="codi-push-error">⚠️ <?php /* translators: 1: last 4 digits of the phone, 2: reason from the bank network */ echo wp_kses(sprintf(__('We could not send the request to the phone ending in <strong>%1$s</strong> (%2$s). Pay with this QR instead.', 'codi-checkout'), esc_html($p['phoneLast4'] ?? ''), esc_html($p['pushError'])), ['strong' => []]); ?></p>
                            <?php endif; ?>
                            <?php if ($p['kind'] === 'qr' && !empty($p['qrImage'])) : ?>
                                <img class="codi-qr codi-qr-sm" alt="<?php /* translators: %d: person number */ echo esc_attr(sprintf(__('QR for person %d', 'codi-checkout'), $p['part'])); ?>"
                                     src="data:image/png;base64,<?php echo esc_attr($p['qrImage']); ?>">
                            <?php else : ?>
                                <p class="codi-push">📲 <?php /* translators: %s: last 4 digits of the phone */ echo wp_kses(sprintf(__('Payment request sent to the phone ending in <strong>%s</strong>. Accept it in your banking app.', 'codi-checkout'), esc_html($p['phoneLast4'] ?? '')), ['strong' => []]); ?></p>
                            <?php endif; ?>
                            <p class="codi-part-state"><?php echo !empty($p['paid']) ? esc_html__('✓ Paid', 'codi-checkout') : esc_html__('Pending', 'codi-checkout'); ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if (!array_filter($parts, fn($p) => !empty($p['paid']))) : ?>
                    <?php $this->render_split_form(__('Change of plans? Split again', 'codi-checkout'),
                        __('Nobody has paid yet, so you can split again. Please ignore the earlier QR codes and requests; if one is paid anyway, the store will refund the difference.', 'codi-checkout')); ?>
                <?php endif; ?>
            <?php else : ?>
                <?php if ($img) : ?>
                    <img class="codi-qr" alt="<?php esc_attr_e('CoDi QR code', 'codi-checkout'); ?>" src="data:image/png;base64,<?php echo esc_attr($img); ?>">
                <?php endif; ?>
                <ol class="codi-steps">
                    <li><?php echo wp_kses(__('Open your banking app and look for <strong>CoDi</strong> or <strong>Pay with QR</strong>.', 'codi-checkout'), ['strong' => []]); ?></li>
                    <li><?php esc_html_e('Scan this code and confirm the payment.', 'codi-checkout'); ?></li>
                    <li><?php esc_html_e('This page updates itself as soon as your payment arrives.', 'codi-checkout'); ?></li>
                </ol>
                <p class="codi-status" id="codi-status" aria-live="polite"><?php esc_html_e('Waiting for your payment…', 'codi-checkout'); ?></p>

                <?php $this->render_split_form(__('Paying as a group? Split the bill', 'codi-checkout')); ?>
            <?php endif; ?>
            <p class="codi-timer" id="codi-timer"></p>
            <?php if (codi_checkout_viewer_is_buyer($order) && !array_filter((array) $parts, fn($p) => !empty($p['paid']))) : ?>
                <p class="codi-cancel" id="codi-cancel"><a href="<?php echo esc_url($order->get_cancel_order_url(wc_get_cart_url())); ?>"
                   onclick="return confirm(<?php echo esc_attr(wp_json_encode(__('Cancel this order? The QR codes will stop working.', 'codi-checkout'))); ?>)"><?php esc_html_e('I don’t want to pay — cancel order', 'codi-checkout'); ?></a></p>
            <?php endif; ?>
        </section>
        <?php
    }

    private function render_split_form($title, $warning = '')
    {
        ?>
        <details class="codi-split" id="codi-split">
            <summary><?php echo esc_html($title); ?></summary>
            <?php if ($warning) : ?><p class="codi-hint codi-resplit-warning"><?php echo esc_html($warning); ?></p><?php endif; ?>
            <form id="codi-split-form">
                <label><?php esc_html_e('How many people?', 'codi-checkout'); ?>
                    <select name="parts" id="codi-split-n">
                        <?php for ($i = 2; $i <= $this->store_options()['maxParts']; $i++) : ?>
                            <option value="<?php echo esc_attr($i); ?>"><?php echo esc_html($i); ?></option>
                        <?php endfor; ?>
                    </select>
                </label>
                <p class="codi-split-each"><?php esc_html_e('Each person pays', 'codi-checkout'); ?> <strong id="codi-split-each"></strong></p>
                <p class="codi-hint"><?php esc_html_e('Optional: enter each person’s mobile number and the request goes straight to their banking app. Leave it empty to get a QR for that person.', 'codi-checkout'); ?></p>
                <div id="codi-split-phones"></div>
                <button type="submit" class="button"><?php esc_html_e('Split the payment', 'codi-checkout'); ?></button>
                <p class="codi-error" id="codi-split-error" role="alert"></p>
            </form>
        </details>
        <?php
    }
}
