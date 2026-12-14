<?php

namespace App\Services;

// Dilempar bila Gemini menjawab tetapi isinya tidak dapat dipakai (kosong, terpotong, atau bukan JSON).
// Berbeda dengan kegagalan jaringan: jawaban seperti ini layak dicoba ulang lewat mekanisme retry.
class GeminiOutputException extends \RuntimeException
{
}
