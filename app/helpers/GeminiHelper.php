<?php
/**
 * GeminiHelper - Pemanggil Gemini API dengan Auto-Fallback Berurutan
 * Platform PPEPP Fakultas
 */

class GeminiHelper
{
    /**
     * Panggil Gemini API. Jika kuota/token model saat ini habis atau model tidak tersedia,
     * otomatis mencoba model di bawahnya secara berurutan sesuai AVAILABLE_GEMINI_MODELS.
     */
    public static function call(
        string $prompt,
        string $userApiKey = '',
        string $geminiModel = DEFAULT_GEMINI_MODEL,
        array $options = []
    ): array {
        $apiKey = trim(!empty($userApiKey) ? $userApiKey : (defined('GEMINI_API_KEY') ? GEMINI_API_KEY : ''));

        if (empty($apiKey) || $apiKey === 'YOUR_GEMINI_API_KEY_HERE') {
            return [
                'success'    => false,
                'error_type' => 'missing_key',
                'error'      => '🔑 API Key Gemini belum terpasang. Silakan masukkan API Key Gemini Anda di menu Pengaturan (Setting) atau Profile Akun.',
            ];
        }

        $selectedModel = !empty($geminiModel) ? trim($geminiModel) : DEFAULT_GEMINI_MODEL;
        $modelsToTry   = self::buildModelCascade($selectedModel);

        $parts = [['text' => $prompt]];
        if (!empty($options['inlineData']) && is_array($options['inlineData'])) {
            $parts[] = ['inlineData' => $options['inlineData']];
        }

        $payload = [
            'contents' => [
                [
                    'parts' => $parts
                ]
            ]
        ];

        if (!empty($options['generationConfig']) && is_array($options['generationConfig'])) {
            $payload['generationConfig'] = $options['generationConfig'];
        }

        $timeout       = (int)($options['timeout'] ?? 45);
        $lastError     = '';
        $lastErrorType = 'api_error';
        $quotaHits     = 0;

        foreach ($modelsToTry as $modelName) {
            $apiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($modelName) . ':generateContent?key=' . urlencode($apiKey);

            $ch = curl_init($apiUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode($payload),
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);

            $response = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);

            if ($curlErr) {
                return [
                    'success'    => false,
                    'error_type' => 'network_error',
                    'error'      => 'Koneksi Error: ' . $curlErr,
                ];
            }

            $data = json_decode((string)$response, true);

            if ($httpCode === 200 && isset($data['candidates'][0]['content']['parts'][0]['text'])) {
                if ($modelName !== $selectedModel) {
                    self::persistFallbackModel($modelName);
                }
                return [
                    'success'    => true,
                    'text'       => (string)$data['candidates'][0]['content']['parts'][0]['text'],
                    'model_used' => $modelName,
                    'switched'   => ($modelName !== $selectedModel),
                ];
            }

            $errMsg   = $data['error']['message'] ?? ('HTTP Status ' . $httpCode);
            $errLower = strtolower((string)$errMsg);

            // Jika API key invalid / ditolak, langsung hentikan (ganti model tidak akan membantu)
            if (self::isInvalidKeyError($httpCode, $errLower)) {
                return [
                    'success'    => false,
                    'error_type' => 'invalid_key',
                    'error'      => '🔑 API Key Gemini Anda tidak valid atau ditolak oleh Google. Silakan periksa kembali API Key Anda di menu Pengaturan (Setting).',
                ];
            }

            // Jika kuota/token habis atau rate limit, lanjut ke model berikutnya di bawahnya
            if (self::isQuotaError($httpCode, $errLower)) {
                $quotaHits++;
                $lastErrorType = 'quota_exceeded';
                $lastError     = $errMsg;
                continue;
            }

            // Jika model belum/tidak tersedia (404/400 model not found), lanjut ke model di bawahnya
            $lastErrorType = 'api_error';
            $lastError     = $errMsg;
        }

        if ($lastErrorType === 'quota_exceeded' || $quotaHits > 0) {
            return [
                'success'    => false,
                'error_type' => 'quota_exceeded',
                'error'      => '⚠️ Kuota / token semua model Gemini yang dicoba telah habis atau melebihi batas penggunaan (Quota Exceeded / Rate Limit). Silakan tunggu beberapa menit atau gunakan API Key Gemini baru.',
            ];
        }

        return [
            'success'    => false,
            'error_type' => $lastErrorType,
            'error'      => 'Gagal mendapatkan respons AI: ' . ($lastError ?: 'Semua model gagal merespons.'),
        ];
    }

    /**
     * Susun daftar model berurutan dari model pilihan ke model-model di bawahnya
     */
    public static function buildModelCascade(string $startModel): array
    {
        $allModels = defined('AVAILABLE_GEMINI_MODELS') ? array_keys(AVAILABLE_GEMINI_MODELS) : [DEFAULT_GEMINI_MODEL];
        $idx = array_search($startModel, $allModels, true);

        if ($idx !== false) {
            return array_slice($allModels, $idx);
        }

        return array_values(array_unique(array_merge([$startModel], $allModels)));
    }

    private static function isQuotaError(int $httpCode, string $errLower): bool
    {
        return $httpCode === 429
            || str_contains($errLower, 'quota')
            || str_contains($errLower, 'resource_exhausted')
            || str_contains($errLower, 'rate limit')
            || str_contains($errLower, 'limit reached')
            || str_contains($errLower, 'exceeded');
    }

    private static function isInvalidKeyError(int $httpCode, string $errLower): bool
    {
        return $httpCode === 403
            || str_contains($errLower, 'api_key_invalid')
            || str_contains($errLower, 'api key not valid')
            || str_contains($errLower, 'permission_denied');
    }

    /**
     * Simpan model fallback yang berhasil ke session & DB user agar otomatis berpindah
     */
    private static function persistFallbackModel(string $modelName): void
    {
        if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
            $_SESSION['user']['gemini_model'] = $modelName;
        }
        $userId = (int)($_SESSION['user_id'] ?? $_SESSION['user']['id'] ?? 0);
        if ($userId > 0 && class_exists('User')) {
            try {
                (new User())->update($userId, ['gemini_model' => $modelName]);
            } catch (\Throwable $ignored) {}
        }
    }
}
