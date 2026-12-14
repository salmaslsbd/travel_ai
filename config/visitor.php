<?php

// config/visitor.php
// Pengaturan token pengunjung (session tanpa login).
return [

    // Nama cookie HttpOnly yang menyimpan token pengunjung
    'cookie_name' => 'visitor_token',

    // Lama token dianggap aktif sejak aktivitas terakhir (hari).
    // Nilai bawaan 30 adalah placeholder sementara, nilai final menunggu keputusan peneliti.
    'session_days' => (int) env('VISITOR_SESSION_DAYS', 30),

];
