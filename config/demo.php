<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Alat simulasi waktu (khusus demo)
    |--------------------------------------------------------------------------
    |
    | Bila true, halaman detail acara Admin menampilkan kartu "Simulasi waktu"
    | (kedaluwarsakan tagihan dan kirim pengingat SLA tanpa menunggu).
    | Bawaan: aktif hanya saat APP_ENV=local. Untuk server demo non-local,
    | tambahkan DEMO_WAKTU_TOOLS=true di .env, lalu matikan setelah demo.
    |
    */

    'waktu_tools' => (bool) env('DEMO_WAKTU_TOOLS', env('APP_ENV', 'production') === 'local'),

];
