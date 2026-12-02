<?php
require_once 'StorageProviderInterface.php';

function revivoTempDir() {
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $candidate = __DIR__ . '/../../tmp'; 
    if (!is_dir($candidate)) {
        @mkdir($candidate, 0775, true);
    }
    if (is_dir($candidate) && is_writable($candidate)) {
        $dir = $candidate;
    } else {
        $dir = sys_get_temp_dir();
    }
    return $dir;
}

class PatrinsProvider implements StorageProviderInterface {
    private $account;
    private $apiKey;
    private $endpoint; 
    private $priority;
    private $accountId;
    private $accountName;

    public function __construct($account) {
        $this->account = $account;
        $this->accountId   = $account['id'];
        $this->accountName = $account['name'] ?? 'Patrins';
        $this->apiKey      = $account['api_key'] ?? '';
        $configuredEndpoint = rtrim($account['endpoint'] ?? 'https://patrins.com/api', '/');
        if (strpos($configuredEndpoint, 'api.patrins.com') !== false) {
            $configuredEndpoint = 'https://patrins.com/api';
        }
        $this->endpoint = $configuredEndpoint;
        $this->priority = $account['priority'] ?? 100;
    }

    public function getProviderName() { return 'patrins'; }
    public function supportsDirectClientUpload() { return false; } 
    public function getAccountId()   { return $this->accountId; }
    public function getAccountName() { return $this->accountName; }
    public function getPriority()    { return $this->priority; }

    public function listAllFileIds() {
        $fileIds = [];
        $page = 1;
        $cursor = null;
        $maxPages = 200;

        for ($i = 0; $i < $maxPages; $i++) {
            $query = $cursor !== null ? ('?cursor=' . urlencode($cursor)) : ('?page=' . $page);
            $res = $this->request('GET', '/files/folder' . $query);
            if ($res['code'] < 200 || $res['code'] >= 300) {
                break; 
            }
            $data = json_decode($res['body'], true);
            if (!is_array($data)) break;

            $items = $data['files'] ?? $data['items'] ?? $data['data'] ?? null;
            if (!is_array($items)) break;

            foreach ($items as $item) {
                if (isset($item['id'])) $fileIds[] = $item['id'];
            }

            if (empty($items)) break;

            $nextCursor = $data['nextCursor'] ?? $data['next_cursor'] ?? $data['nextPageToken'] ?? null;
            $hasMore = $data['hasMore'] ?? $data['has_more'] ?? null;
            if ($nextCursor) {
                $cursor = $nextCursor;
            } elseif ($hasMore === true || (is_array($items) && count($items) >= 50)) {
                $page++;
                $cursor = null;
            } else {
                break; 
            }
        }

        return $fileIds;
    }

    private function request($method, $path, $jsonBody = null, $rawBody = null, $extraHeaders = [], $timeout = 30) {
        $url = $this->endpoint . $path;
        $headers = array_merge([
            'Authorization: Bearer ' . $this->apiKey,
        ], $extraHeaders);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);

        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($jsonBody));
        } elseif ($rawBody !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errNo = curl_errno($ch);
        $errMsg = curl_error($ch);
        curl_close($ch);

        if ($errNo !== 0) {
            throw new Exception("Patrins: errore di connessione verso $url ($errNo - $errMsg)");
        }

        return ['code' => $httpCode, 'body' => $response];
    }

    public function getQuota($forceRefresh = false) {
        $db = Database::getInstance()->getPDO();

        $stmt = $db->prepare("SELECT total_storage, used_storage, available_storage, last_quota_check FROM storage_accounts WHERE id = ?");
        $stmt->execute([$this->accountId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $apiQuota = $this->fetchQuotaFromApi();
            $total = $apiQuota['total'] ?? (8 * 1024 * 1024 * 1024);
            $used = $apiQuota['used'] ?? 0;
            $available = max(0, $total - $used);

            $insert = $db->prepare("INSERT INTO storage_accounts (id, provider, name, total_storage, used_storage, available_storage, last_quota_check) VALUES (?, ?, ?, ?, ?, ?, NOW())");
            $insert->execute([$this->accountId, 'patrins', $this->accountName, $total, $used, $available]);
            return ['total' => $total, 'used' => $used, 'available' => $available];
        }

        if ($forceRefresh || (time() - strtotime($row['last_quota_check']) > 3600)) {
            $apiQuota = $this->fetchQuotaFromApi();
            if ($apiQuota !== null) {
                $update = $db->prepare("UPDATE storage_accounts SET total_storage = ?, used_storage = ?, available_storage = ?, last_quota_check = NOW() WHERE id = ?");
                $update->execute([$apiQuota['total'], $apiQuota['used'], $apiQuota['available'], $this->accountId]);
                return $apiQuota;
            }
        }

        return [
            'total'     => (int)$row['total_storage'],
            'used'      => (int)$row['used_storage'],
            'available' => (int)$row['available_storage']
        ];
    }

    private function fetchQuotaFromApi() {
        try {
            $res = $this->request('GET', '/auth/me');
        } catch (Exception $e) {
            return null;
        }

        if ($res['code'] >= 200 && $res['code'] < 300) {
            $data = json_decode($res['body'], true);
            $user = $data['user'] ?? null;
            if ($user && isset($user['storage_limit'])) {
                $total = (int)$user['storage_limit'];
                $used = (int)($user['storage_used'] ?? 0);
                return [
                    'total'     => $total,
                    'used'      => $used,
                    'available' => max(0, $total - $used)
                ];
            }
        }
        return null;
    }

    public function upload($localFilePath, $destinationPath) {
        $fileSize = filesize($localFilePath);
        $filename = basename($destinationPath);
        $mimeType = mime_content_type($localFilePath) ?: 'application/octet-stream';

        $initRes = $this->request('POST', '/upload-direct/init', [
            'fileName' => $filename,
            'fileSize' => $fileSize,
            'mimeType' => $mimeType,
        ]);
        if ($initRes['code'] < 200 || $initRes['code'] >= 300) {
            throw new Exception("Patrins upload init failed: HTTP {$initRes['code']} - " . substr($initRes['body'], 0, 300));
        }
        $initData = json_decode($initRes['body'], true);
        $uploadId = $initData['uploadId'] ?? null;
        $uploadUrl = $initData['uploadUrl'] ?? null;
        if (!$uploadId || !$uploadUrl) {
            throw new Exception('Patrins upload init: risposta senza uploadId/uploadUrl - ' . substr($initRes['body'], 0, 300));
        }

        if (strpos($uploadUrl, 'http') === 0) {
            $putUrl = $uploadUrl;
        } else {
            $parsedBase = parse_url($this->endpoint);
            $domainRoot = $parsedBase['scheme'] . '://' . $parsedBase['host'];
            $putUrl = $domainRoot . '/' . ltrim($uploadUrl, '/');
        }
        $fileSize2 = filesize($localFilePath);

        $doPut = function () use ($putUrl, $localFilePath, $fileSize2) {
            $fp = fopen($localFilePath, 'rb');
            $ch = curl_init($putUrl);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $this->apiKey,
                'Content-Type: application/octet-stream',
                'Content-Length: ' . $fileSize2,
                'Expect:',
            ]);
            curl_setopt($ch, CURLOPT_UPLOAD, true);
            curl_setopt($ch, CURLOPT_INFILE, $fp);
            curl_setopt($ch, CURLOPT_INFILESIZE, $fileSize2);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 600);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errNo = curl_errno($ch);
            $errMsg = curl_error($ch);
            curl_close($ch);
            fclose($fp);
            return [$resp, $code, $errNo, $errMsg];
        };

        list($putResponse, $putHttpCode, $putErrNo, $putErrMsg) = $doPut();

        if ($putErrNo !== 0) {
            list($putResponse, $putHttpCode, $putErrNo, $putErrMsg) = $doPut();
        }

        if ($putErrNo !== 0) {
            throw new Exception("Patrins upload (PUT bytes) errore di connessione: $putErrNo - $putErrMsg");
        }
        if ($putHttpCode < 200 || $putHttpCode >= 300) {
            throw new Exception("Patrins upload (PUT bytes) failed: HTTP $putHttpCode - " . substr($putResponse, 0, 300));
        }

        $finalizeRes = $this->request('POST', '/upload-finalize', ['uploadId' => $uploadId]);
        if ($finalizeRes['code'] < 200 || $finalizeRes['code'] >= 300) {
            throw new Exception("Patrins upload finalize failed: HTTP {$finalizeRes['code']} - " . substr($finalizeRes['body'], 0, 300));
        }
        $finalizeData = json_decode($finalizeRes['body'], true);
        $fileId = $finalizeData['file']['id'] ?? $uploadId;

        return ['file_id' => $fileId];
    }

    public function download($storagePath, $localPath, $timeoutSeconds = 0) {
        $fileId = $storagePath;

        $tmpZipPath = revivoTempDir() . '/patrins_bulk_' . uniqid() . '.zip';
        $fp = fopen($tmpZipPath, 'wb');
        if (!$fp) {
            throw new Exception("Patrins download (bulk): impossibile creare il file temporaneo '$tmpZipPath'.");
        }

        $ch = curl_init(rtrim($this->endpoint, '/') . '/download/bulk');
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['fileIds' => [$fileId]]));
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeoutSeconds);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1024); 
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, 120);   
        curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrNo = curl_errno($ch);
        $curlErrMsg = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if ($curlErrNo !== 0) {
            @unlink($tmpZipPath);
            throw new Exception("Patrins download (bulk) errore di connessione per file_id '$fileId': $curlErrNo - $curlErrMsg");
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            
            $errBody = @file_get_contents($tmpZipPath, false, null, 0, 300);
            @unlink($tmpZipPath);
            throw new Exception("Patrins download (bulk) fallito per file_id '$fileId': HTTP $httpCode - " . substr((string)$errBody, 0, 300));
        }

        try {
            $zip = new ZipArchive();
            if ($zip->open($tmpZipPath) !== true) {
                throw new Exception("Patrins download (bulk): impossibile aprire lo ZIP restituito per file_id '$fileId' (file corrotto o risposta inattesa).");
            }
            if ($zip->numFiles < 1) {
                $zip->close();
                throw new Exception("Patrins download (bulk): lo ZIP restituito per file_id '$fileId' e' vuoto.");
            }

            $statIndex = $zip->statIndex(0);
            $entryName = $zip->getNameIndex(0);
            if ($entryName === false) {
                $zip->close();
                throw new Exception("Patrins download (bulk): impossibile leggere il nome del file dentro lo ZIP per file_id '$fileId'.");
            }

            $extractDir = revivoTempDir() . '/patrins_extract_' . uniqid();
            if (!mkdir($extractDir, 0777, true)) {
                $zip->close();
                throw new Exception("Patrins download (bulk): impossibile creare la cartella temporanea di estrazione per file_id '$fileId'.");
            }

            if (!$zip->extractTo($extractDir, $entryName)) {
                $zip->close();
                @unlink($extractDir . '/' . $entryName);
                @rmdir($extractDir);
                throw new Exception("Patrins download (bulk): impossibile estrarre il file dallo ZIP per file_id '$fileId'.");
            }
            $zip->close();

            $extractedPath = $extractDir . '/' . $entryName;
            if (!file_exists($extractedPath)) {
                @rmdir($extractDir);
                throw new Exception("Patrins download (bulk): file estratto non trovato al percorso atteso per file_id '$fileId'.");
            }

            if (!rename($extractedPath, $localPath)) {
                @unlink($extractedPath);
                @rmdir($extractDir);
                throw new Exception("Patrins download (bulk): impossibile spostare il file estratto in '$localPath'.");
            }
            @rmdir($extractDir);

            if ($statIndex && isset($statIndex['size'])) {
                $writtenSize = filesize($localPath);
                if ($writtenSize !== (int)$statIndex['size']) {
                    @unlink($localPath);
                    throw new Exception("Patrins download (bulk): dimensione del file estratto ($writtenSize) non corrisponde a quella attesa ({$statIndex['size']}) per file_id '$fileId'.");
                }
            }

            return true;
        } finally {
            if (file_exists($tmpZipPath)) unlink($tmpZipPath);
        }
    }

    public function delete($storagePath) {
        $res = $this->request('DELETE', '/files/' . urlencode($storagePath));
        if ($res['code'] >= 200 && $res['code'] < 300) {
            return true;
        }
        throw new Exception("Patrins delete failed: HTTP {$res['code']} - " . substr($res['body'], 0, 200));
    }

    public function getDirectReadUrl($storagePath) {
        throw new Exception('Patrins non supporta la lettura remota via Range request necessaria per elaborare ZIP di grandi dimensioni senza scaricarli per intero. Usa un account Backblaze per l\'import di chat con file .zip di grandi dimensioni.');
    }

    public function getReadAuthHeaderForDirectRead($storagePath) {
        throw new Exception('Patrins non supporta la lettura remota via Range request.');
    }

    public function initiateMultipartUpload($storagePath) {
        throw new Exception('Patrins non supporta upload multipart diretto dal browser: usa il flusso server-side (upload()).');
    }

    public function generatePresignedPartUrl($storagePath, $uploadId, $partNumber) {
        throw new Exception('Patrins non supporta URL presigned diretti.');
    }

    public function completeMultipartUpload($storagePath, $uploadId, $parts) {
        throw new Exception('Patrins non supporta upload multipart diretto dal browser.');
    }

    public function listUploadedParts($storagePath, $uploadId) {
        throw new Exception('Patrins non supporta upload multipart diretto dal browser.');
    }

    public function abortMultipartUpload($storagePath, $uploadId) {
        return true;
    }
}
