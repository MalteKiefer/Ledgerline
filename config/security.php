<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Block private / loopback outbound targets
    |--------------------------------------------------------------------------
    |
    | Server-issued outbound requests (Paperless, NTFY, webhooks) always refuse
    | link-local / cloud-metadata addresses. This app is single-tenant and
    | self-hosted, so LAN and loopback targets (e.g. a Paperless instance on the
    | same host) are permitted by default outside Laravel Cloud. On Cloud,
    | private, loopback and reserved ranges are rejected unless the operator
    | explicitly enables a reviewed private integration.
    |
    */

    'block_private_hosts' => match (env('SECURITY_BLOCK_PRIVATE_HOSTS')) {
        true, '1' => true,
        false, '0' => false,
        default => laravel_cloud(),
    },

];
