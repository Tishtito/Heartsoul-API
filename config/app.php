<?php

// Only the options this project changes. Laravel merges these over its own defaults.

return [

    'name' => env('APP_NAME', 'HeartSoul Attendance'),

    // Attendance dates ("today", back-fill limits) are worked out in Kenyan time.
    'timezone' => env('APP_TIMEZONE', 'Africa/Nairobi'),

];
