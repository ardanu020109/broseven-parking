<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Akun Super Admin Pertama
    |--------------------------------------------------------------------------
    | Dipakai oleh SuperAdminSeeder. Isi lewat file .env. Jika email atau
    | password kosong, seeder tidak membuat akun apa pun.
    */
    'super_admin' => [
        'name' => env('SUPERADMIN_NAME', 'Super Admin'),
        'email' => env('SUPERADMIN_EMAIL'),
        'phone' => env('SUPERADMIN_PHONE'),
        'password' => env('SUPERADMIN_PASSWORD'),
    ],

];
