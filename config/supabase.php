<?php

return [
    'url' => env('SUPABASE_URL'),
    'publishable_key' => env('SUPABASE_PUBLISHABLE_KEY'),
    // Reserved for explicitly reviewed administrative tooling, never normal requests.
    'secret_key' => env('SUPABASE_SECRET_KEY'),
];
