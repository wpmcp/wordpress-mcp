<?php

namespace WPMCP\Tests\Free\Auth;

use WPMCP\Auth\Client_Store;

/**
 * Registers fixed client_ids as dynamic registration rows, for tests that
 * issue tokens straight from the stores under a made-up client_id.
 *
 * Since issue #1291 a token is honoured only while its client is still
 * registered (or admitted by its metadata document), so a token bound to a
 * client_id nothing knows reads as a revoked client's and is refused.
 */
trait Registered_Clients
{
    protected static function register_clients(string ...$client_ids): void
    {
        $stored = get_option(Client_Store::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        foreach ($client_ids as $client_id) {
            $stored[ $client_id ] = [
                'client_id'          => $client_id,
                'client_secret_hash' => hash('sha256', 'secret_' . $client_id),
                'client_name'        => $client_id,
                'redirect_uris'      => ['https://example.com/cb'],
                'created_at'         => time(),
                'fingerprint'        => hash('sha256', $client_id),
            ];
        }
        update_option(Client_Store::OPTION, $stored);
    }
}
