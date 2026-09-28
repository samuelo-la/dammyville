<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Authoritative School
    |--------------------------------------------------------------------------
    |
    | A single-school deployment must explicitly identify its school. Runtime
    | code must never infer the active school from database record ordering.
    |
    */
    'id' => env('SCHOOL_ID'),
];
