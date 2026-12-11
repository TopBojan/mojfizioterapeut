<?php

/**
 * One-off WP-CLI command: fill in appointment details for bookings that were
 * recorded (event URI only) before appointments were stored.
 *
 *   CALENDLY_TOKEN=xxxx wp mf calendly-backfill --dry-run
 *   CALENDLY_TOKEN=xxxx wp mf calendly-backfill
 */

if (!defined('WP_CLI') || !WP_CLI) {
    return;
}

function mf_calendly_api_get($url, $token)
{
    if (strpos($url, 'https://api.calendly.com/') !== 0) {
        return null;
    }

    $response = wp_remote_get($url, array(
        'timeout' => 20,
        'headers' => array('Authorization' => 'Bearer ' . $token),
    ));

    if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
        return null;
    }

    return json_decode(wp_remote_retrieve_body($response), true);
}

WP_CLI::add_command('mf calendly-backfill', function ($args, $assoc_args) {
    $token = getenv('CALENDLY_TOKEN');
    $dry = !empty($assoc_args['dry-run']);

    if (!$token) {
        WP_CLI::error('Set CALENDLY_TOKEN in the environment.');
    }

    $users = get_users(array('meta_key' => 'mf_calendly_event_uris', 'fields' => 'all'));
    $saved = $skipped = $failed = 0;

    foreach ($users as $user) {
        $uris = get_user_meta($user->ID, 'mf_calendly_event_uris', true);

        foreach ((array) $uris as $uri) {
            $event = mf_calendly_api_get($uri, $token);

            if (empty($event['resource'])) {
                WP_CLI::warning("{$user->user_email}: could not fetch {$uri}");
                $failed++;
                continue;
            }

            $event = $event['resource'];

            if (($event['status'] ?? '') === 'canceled') {
                WP_CLI::log("{$user->user_email}: {$uri} is canceled, skipped (credit not changed)");
                $skipped++;
                continue;
            }

            if (strtotime($event['end_time'] ?? '') < time()) {
                $skipped++;
                continue;
            }

            $invitees = mf_calendly_api_get($uri . '/invitees', $token);
            $invitee = array();

            foreach ((array) ($invitees['collection'] ?? array()) as $candidate) {
                if (($candidate['status'] ?? '') === 'canceled') {
                    continue;
                }

                if (!$invitee || strcasecmp($candidate['email'] ?? '', $user->user_email) === 0) {
                    $invitee = $candidate;
                }
            }

            WP_CLI::log("{$user->user_email}: {$event['start_time']} {$event['name']}" . ($dry ? ' (dry run)' : ''));

            if (!$dry) {
                mf_calendly_save_appointment($user->ID, $uri, $event, $invitee);
            }

            $saved++;
        }
    }

    WP_CLI::success("Upcoming: {$saved}, skipped: {$skipped}, failed: {$failed}" . ($dry ? ' (nothing written)' : ''));
});
