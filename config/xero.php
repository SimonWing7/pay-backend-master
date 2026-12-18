<?php

// Xero integration (merchants' accounting). Off unless XERO_ENABLED=true, so it
// can be switched on for staging and a pilot merchant first.
return [
    'enabled' => (bool) env('XERO_ENABLED', false),

    // The Edfundo Pay app registered at developer.xero.com. Keep these in .env
    // only, never in the database.
    'client_id' => env('XERO_CLIENT_ID', ''),
    'client_secret' => env('XERO_CLIENT_SECRET', ''),

    // Must match a redirect URI registered on the Xero app exactly. Leave empty
    // to use this site's own /merchant/integrations/xero/callback.
    'redirect_uri' => env('XERO_REDIRECT_URI', ''),

    // Apps created after 2 March 2026 only accept Xero's granular scopes. These
    // are the least we need: create received-money entries and invoices, record
    // payments against invoices, find or create the payer as a contact, and read
    // the chart of accounts and organisation.
    'scopes' => env('XERO_SCOPES', 'offline_access accounting.banktransactions accounting.invoices accounting.payments accounting.contacts accounting.settings.read'),

    'authorize_url' => 'https://login.xero.com/identity/connect/authorize',
    'token_url' => 'https://identity.xero.com/connect/token',
    'connections_url' => 'https://api.xero.com/connections',
    'api_url' => 'https://api.xero.com/api.xro/2.0',

    // Edfundo Pay only takes AED, so only an AED organisation can be sent payments.
    'currency' => 'AED',

    // Seconds to wait before each retry of a payment Xero could not take yet.
    'retry_delays' => [60, 300, 900, 3600, 10800],

    // Payments sent to Xero per run of xero:post-payments (every minute). Xero
    // allows 60 calls a minute per organisation.
    'batch_size' => (int) env('XERO_BATCH_SIZE', 30),

    // Invoices created in Xero per merchant per run of xero:create-invoices (every
    // minute). Each one can take up to four Xero calls (finding or making the
    // contact, then the invoice) against a limit of 60 a minute.
    'invoice_batch_size' => (int) env('XERO_INVOICE_BATCH_SIZE', 12),
];
