<?php

add_action('pmpro_after_change_membership_level', 'mf_calendly_grant_credits', 10, 2);
add_action('pmpro_subscription_payment_completed', 'mf_calendly_grant_credits_on_renewal');
add_action('rest_api_init', 'mf_calendly_register_webhook');

function mf_calendly_credits($user_id = 0)
{
    $user_id = $user_id ? (int) $user_id : get_current_user_id();

    if (!$user_id || !mf_user_has_membership($user_id)) {
        return 0;
    }

    $credits = get_user_meta($user_id, 'mf_calendly_credits', true);

    if ($credits === '') {
        update_user_meta($user_id, 'mf_calendly_credits', MF_CALENDLY_CREDITS);
        return MF_CALENDLY_CREDITS;
    }

    return max(0, (int) $credits);
}

function mf_calendly_grant_credits($level_id, $user_id)
{
    if ((int) $level_id > 0 && (int) $user_id > 0) {
        update_user_meta((int) $user_id, 'mf_calendly_credits', MF_CALENDLY_CREDITS);
    }
}

function mf_calendly_grant_credits_on_renewal($order)
{
    $user_id = 0;

    if (is_object($order) && !empty($order->user_id)) {
        $user_id = (int) $order->user_id;
    }

    if ($user_id && mf_user_has_membership($user_id)) {
        update_user_meta($user_id, 'mf_calendly_credits', MF_CALENDLY_CREDITS);
    }
}

function mf_calendly_record_booking($user_id, $event_uri)
{
    $user_id = (int) $user_id;
    $event_uri = esc_url_raw($event_uri);

    if (!$user_id || strpos($event_uri, 'https://api.calendly.com/') !== 0 || !mf_user_has_membership($user_id)) {
        return mf_calendly_credits($user_id);
    }

    $seen = get_user_meta($user_id, 'mf_calendly_event_uris', true);
    $seen = is_array($seen) ? $seen : array();

    if (!in_array($event_uri, $seen, true)) {
        $credits = mf_calendly_credits($user_id);

        if ($credits > 0) {
            update_user_meta($user_id, 'mf_calendly_credits', $credits - 1);
        }

        $seen[] = $event_uri;
        update_user_meta($user_id, 'mf_calendly_event_uris', $seen);
    }

    return mf_calendly_credits($user_id);
}

function mf_calendly_appointments($user_id = 0, $upcoming_only = true)
{
    $user_id = $user_id ? (int) $user_id : get_current_user_id();
    $items = $user_id ? get_user_meta($user_id, 'mf_calendly_appointments', true) : array();
    $items = is_array($items) ? $items : array();

    if ($upcoming_only) {
        $now = time();
        $items = array_filter($items, function ($item) use ($now) {
            return !empty($item['end']) && (int) $item['end'] >= $now;
        });
    }

    uasort($items, function ($a, $b) {
        return (int) $a['start'] <=> (int) $b['start'];
    });

    return $items;
}

function mf_calendly_save_appointment($user_id, $event_uri, $scheduled_event, $invitee)
{
    $start = strtotime((string) ($scheduled_event['start_time'] ?? ''));
    $end = strtotime((string) ($scheduled_event['end_time'] ?? ''));

    if (!$start) {
        return;
    }

    $items = get_user_meta($user_id, 'mf_calendly_appointments', true);
    $items = is_array($items) ? $items : array();

    $items[$event_uri] = array(
        'name'           => sanitize_text_field($scheduled_event['name'] ?? ''),
        'start'          => $start,
        'end'            => $end ? $end : $start + HOUR_IN_SECONDS,
        'cancel_url'     => esc_url_raw($invitee['cancel_url'] ?? ''),
        'reschedule_url' => esc_url_raw($invitee['reschedule_url'] ?? ''),
    );

    update_user_meta($user_id, 'mf_calendly_appointments', $items);
}

function mf_calendly_cancel_booking($user_id, $event_uri)
{
    $user_id = (int) $user_id;

    $items = get_user_meta($user_id, 'mf_calendly_appointments', true);

    if (is_array($items) && isset($items[$event_uri])) {
        unset($items[$event_uri]);
        update_user_meta($user_id, 'mf_calendly_appointments', $items);
    }

    $seen = get_user_meta($user_id, 'mf_calendly_event_uris', true);
    $seen = is_array($seen) ? $seen : array();
    $index = array_search($event_uri, $seen, true);

    // Give the credit back only once, and only for a booking we counted.
    if ($index !== false) {
        unset($seen[$index]);
        update_user_meta($user_id, 'mf_calendly_event_uris', array_values($seen));
        update_user_meta($user_id, 'mf_calendly_credits', min(MF_CALENDLY_CREDITS, mf_calendly_credits($user_id) + 1));
    }
}

function mf_calendly_register_webhook()
{
    register_rest_route('mf/v1', '/calendly', array(
        'methods'             => 'POST',
        'callback'            => 'mf_calendly_webhook',
        'permission_callback' => '__return_true',
    ));

    register_rest_route('mf/v1', '/calendly-booked', array(
        'methods'             => 'POST',
        'callback'            => 'mf_calendly_booked',
        'permission_callback' => 'is_user_logged_in',
    ));
}

function mf_calendly_signature_ok($body, $header, $secret)
{
    if (!$body || !$header || !$secret) {
        return false;
    }

    $parts = array();

    foreach (explode(',', $header) as $piece) {
        $pair = explode('=', trim($piece), 2);

        if (count($pair) === 2) {
            $parts[$pair[0]] = $pair[1];
        }
    }

    if (empty($parts['t']) || empty($parts['v1'])) {
        return false;
    }

    $expected = hash_hmac('sha256', $parts['t'] . '.' . $body, $secret);

    return hash_equals($expected, $parts['v1']);
}

function mf_calendly_webhook(WP_REST_Request $request)
{
    $secret = function_exists('get_field') ? (string) get_field('calendly_webhook_secret', 'option') : '';
    $body = $request->get_body();
    $header = $request->get_header('calendly-webhook-signature');

    if (!$secret || !mf_calendly_signature_ok($body, $header, $secret)) {
        return new WP_REST_Response(array('ok' => false), 401);
    }

    $data = json_decode($body, true);
    $event = is_array($data) ? ($data['event'] ?? '') : '';

    if (!in_array($event, array('invitee.created', 'invitee.canceled'), true)) {
        return new WP_REST_Response(array('ok' => true, 'ignored' => true), 200);
    }

    $payload = $data['payload'] ?? array();
    $email = sanitize_email($payload['email'] ?? '');
    $event_uri = $payload['scheduled_event']['uri'] ?? ($payload['uri'] ?? '');
    $user = $email ? get_user_by('email', $email) : false;

    if (!$user || !$event_uri || !mf_user_has_membership($user->ID)) {
        return new WP_REST_Response(array('ok' => true, 'matched' => false), 200);
    }

    if ($event === 'invitee.canceled') {
        mf_calendly_cancel_booking($user->ID, $event_uri);

        return new WP_REST_Response(array('ok' => true, 'credits' => mf_calendly_credits($user->ID)), 200);
    }

    $credits = mf_calendly_record_booking($user->ID, $event_uri);
    mf_calendly_save_appointment($user->ID, $event_uri, $payload['scheduled_event'] ?? array(), $payload);

    return new WP_REST_Response(array('ok' => true, 'credits' => $credits), 200);
}

function mf_calendly_booked(WP_REST_Request $request)
{
    $event_uri = (string) $request->get_param('event_uri');
    $credits = mf_calendly_record_booking(get_current_user_id(), $event_uri);

    return new WP_REST_Response(array(
        'ok' => true,
        'credits' => $credits,
    ), 200);
}
