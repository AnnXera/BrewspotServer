<?php

return [
    // Refuse register actions outside the cafe's opening hours (see EnsurePosOpen).
    'enforce_opening_hours' => env('POS_ENFORCE_OPENING_HOURS', true),

    // Cash drawer counts that are short or over by more than this (pesos) need a manager's PIN.
    'cash_variance_limit' => env('POS_CASH_VARIANCE_LIMIT', 50),
];
