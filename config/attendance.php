<?php

return [

    // Where messages from the website contact form are delivered.
    'contact_email' => env('CONTACT_EMAIL', 'info@theheartsoul.co.ke'),

    // How long a sign-in lasts (admin app and teacher portal), in days from login.
    'token_lifetime_days' => (int) env('TOKEN_LIFETIME_DAYS', 30),

    // Teacher portal link used in invitation emails.
    'teacher_portal_url' => env('TEACHER_PORTAL_URL', 'https://portal.heartsoul.codepasstech.top'),

    // Learners below this attendance rate (percent) appear on the frequent-absence list.
    'chronic_absence_threshold' => (int) env('CHRONIC_ABSENCE_THRESHOLD', 80),

    // Days of the week that are school days (ISO-8601: 1 = Monday ... 7 = Sunday).
    'school_week_days' => [1, 2, 3, 4, 5],

    // First Super Admin, created by the database seeder.
    'super_admin' => [
        'name' => env('SUPER_ADMIN_NAME', 'Super Admin'),
        'email' => env('SUPER_ADMIN_EMAIL', 'admin@theheartsoul.co.ke'),
        'password' => env('SUPER_ADMIN_PASSWORD', 'ChangeMe@2026'),
    ],

];
