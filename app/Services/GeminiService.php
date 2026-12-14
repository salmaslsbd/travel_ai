<?php
// app/Services/GeminiService.php
namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiService
{
    /**
     * Panggil Gemini dengan Structured Output dan kembalikan hasilnya sebagai array.
     * Throw GeminiOutputException bila jawaban tidak dapat dipakai, RuntimeException bila Gemini tidak terjangkau.
     */
    public function generateJson(string $prompt, ?array $schema = null): array
    {
        return $this->parseJson($this->generate($prompt,$schema));
    }

    /**
     * Kirim prompt dan kembalikan teks jawaban (JSON).
     * API key dikirim lewat header x-goog-api-key sehingga tidak masuk URL maupun log.
     */
    public function generate(string $prompt, ?array $schema = null): string
    {
        $key = config('services.gemini.key');

        if (! $key) {
            throw new \RuntimeException('GEMINI_API_KEY belum diisi di .env.');
        }

        $model = config('rag.gemini_model');
        $url   = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

        $generationConfig = [
            // Temperatur rendah sesuai proposal agar jawaban konsisten
            'temperature'      => config('rag.temperature'),
            'maxOutputTokens'  => config('rag.max_output_tokens'),
            // Structured Output: jawaban dipaksa berformat JSON
            'responseMimeType' => 'application/json',
        ];

        if ($schema && config('rag.use_response_schema')) {
            $generationConfig['responseSchema'] =$schema;
        }

        $body = [
            'contents'         => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => $generationConfig,
        ];

        $attempts = 3;

        for ($i = 1; $i <= $attempts; $i++) {
            try {
                $response = Http::withHeaders(['x-goog-api-key' =>$key])
                    ->timeout((int) config('rag.gemini_timeout', 30))
                    ->post($url,$body);
            } catch (ConnectionException $e) {
                Log::error('Gemini tidak terjangkau', ['message' => $e->getMessage()]);
                throw new \RuntimeException('Tidak dapat terhubung ke Gemini API.', 0, $e);
            }

            // Server Gemini sibuk (503) atau kena limit sementara (429): tunggu bertahap lalu coba lagi
            if (in_array($response->status(), [429, 503], true) && $i <$attempts) {
                Log::warning("Gemini {$response->status()}, percobaan {$i}/{$attempts}", ['model' => $model]);
                sleep($i * 2);
                continue;
            }

            if ($response->failed()) {
                Log::error('Gemini API error', [
                    'model'   => $model,
                    'status'  => $response->status(),
                    'message' => $response->json('error.message'),
                ]);
                throw new \RuntimeException('Gemini API gagal (status ' . $response->status() . ').');
            }

            return $this->extractText($response->json());
        }

        throw new \RuntimeException('Gemini API tidak tersedia, coba beberapa menit lagi.');
    }

    // Ambil teks jawaban, abaikan bagian "thought" bila model mengirimnya
    private function extractText(array $json): string
    {
        $text = '';

        foreach ($json['candidates'][0]['content']['parts'] ?? [] as$part) {
            if (! empty($part['thought'])) {
                continue;
            }
            $text .=$part['text'] ?? '';
        }

        if (trim($text) === '') {$reason = $json['candidates'][0]['finishReason'] ?? ($json['promptFeedback']['blockReason'] ?? 'tidak diketahui');
            throw new GeminiOutputException('Gemini tidak mengembalikan teks (alasan: ' . $reason . ').');
        }

        return $text;
    }

    /**
     * Ubah teks jawaban menjadi array. Pembungkus ```json dibuang bila ada.
     */
    public function parseJson(string $text): array
    {
        $clean   = trim(preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($text)));
        $decoded = json_decode($clean, true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            Log::error('JSON dari Gemini tidak valid', ['awal' => mb_substr($text, 0, 300)]);
            throw new GeminiOutputException('Jawaban Gemini bukan JSON yang valid.');
        }

        return $decoded;
    }
}