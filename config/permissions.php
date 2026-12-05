<?php
// Role -> allowed module map.
// Admin-only User Management is enforced with requireRole(['admin']).
return [
    'admin'      => ['patients','appointments','staff','payroll','financial','inventory','referral','reports','audit','created_account','analytics'],
    'doctor'     => ['patients','appointments','referral','reports'],
    'nurse'      => ['patients','appointments','reports'],
    'bhw'        => ['patients','appointments','referral'],
    'frontdesk'  => ['patients','appointments'],
    'pharmacist' => ['inventory','reports'],
    'hr'         => ['staff','payroll','reports'],
    'bookkeeper' => ['financial','reports'],
];
