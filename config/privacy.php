<?php

// EA-4 (POPIA s14: records are not kept longer than their purpose needs). How long the audit and notification records
// that hold personal information are kept after they stop being current. The owner may change any period here or by
// environment; the privacy policy states the same periods. Business files themselves are the company's records and
// follow the company's own choices (and the 30-day trash), not these periods.
return [
    'retention_months' => [
        // The sharing audit trail: who shared what with which address, opened, renewed, revoked.
        'share_events' => (int) env('PRIVACY_SHARE_EVENTS_MONTHS', 24),
        // Shares that have ended (expired, revoked or declined), with the recipient's address.
        'ended_shares' => (int) env('PRIVACY_ENDED_SHARES_MONTHS', 24),
        // Activity flags once an owner or administrator has decided them; open flags are never pruned.
        'decided_flags' => (int) env('PRIVACY_DECIDED_FLAGS_MONTHS', 24),
        // Which platform stored, updated or trashed which file (no personal data beyond the company link).
        'platform_events' => (int) env('PRIVACY_PLATFORM_EVENTS_MONTHS', 24),
        // Bell notices: read ones go sooner than unread ones.
        'read_notifications' => (int) env('PRIVACY_READ_NOTICES_MONTHS', 6),
        'unread_notifications' => (int) env('PRIVACY_UNREAD_NOTICES_MONTHS', 12),
    ],

    // Sign-in claim codes (an address and a hashed code) are removed this many days after they expire.
    'claim_days' => (int) env('PRIVACY_CLAIM_DAYS', 7),
];
