<?php
require_once 'StorageProviderInterface.php';

class BackblazeProvider implements StorageProviderInterface {
    private $bucket;
    private $endpoint;
    private $keyId;
    private $appKey;
    private $priority;
    private $accountId;
    private $accountName;
    private $publicBaseUrl;

    public function __construct($account) {
        $this->accountId   = $account['id'];
        $this->accountName = $account['name'] ?? 'Backblaze';
        $this->bucket      = $account['bucket'];
        $this->endpoint    = $account['endpoint'];
        $this->keyId       = $account['key_id'];
        $this->appKey      = $account['application_key'];
        $this->priority    = $account['priority'] ?? 100;
        $this->publicBaseUrl = isset($account['public_base_url']) ? rtrim((string)$account['public_base_url'], '/') : '';
    }

    public function getProviderName() { return 'backblaze'; }
    public function getAccountId()   { return $this->accountId; }
    public function getAccountName() { return $this->accountName; }
    public function getPriority()    { return $this->priority; }

    private function encodeStoragePath($storagePath) {
        $segments = explode('/', ltrim($storagePath, '/'));
        $segments = array_map('rawurlencode', $segments);
        return implode('/', $segments);
    }

    public function getDirectReadUrl($storagePath) {
        return "https://{$this->endpoint}/{$this->bucket}/" . $this->encodeStoragePath($storagePath);
    }

    public function getReadAuthHeaderForDirectRead($storagePath) {
        $url = $this->getDirectReadUrl($storagePath);
        return function ($method, $start, $end) use ($url) {
            return $this->signRequest($method, $url, '');
        };
    }

    public function supportsSignedReadUrl() {
        return true;
    }


    public function generatePresignedGetUrl($storagePath, $expiresSeconds = 3600) {
        $expiresSeconds = max(60, min(86400, (int)$expiresSeconds));
        $path = '/' . $this->bucket . '/' . $this->encodeStoragePath($storagePath);
        $algorithm = 'AWS4-HMAC-SHA256';
        $date = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $region = 'eu-central-003';
        $service = 's3';
        $credentialScope = $dateStamp . '/' . $region . '/' . $service . '/aws4_request';
        $signedHeaders = 'host';
        $queryParams = [
            'X-Amz-Algorithm'     => $algorithm,
            'X-Amz-Credential'    => $this->keyId . '/' . $credentialScope,
            'X-Amz-Date'          => $date,
            'X-Amz-Expires'       => (string)$expiresSeconds,
            'X-Amz-SignedHeaders' => $signedHeaders,
        ];
        ksort($queryParams);
        $parts = [];
        foreach ($queryParams as $k => $v) {
            $parts[] = rawurlencode($k) . '=' . rawurlencode($v);
        }
        $canonicalQueryString = implode('&', $parts);

        $canonicalRequest = "GET\n"
            . $path . "\n"
            . $canonicalQueryString . "\n"
            . 'host:' . $this->endpoint . "\n\n"
            . $signedHeaders . "\n"
            . 'UNSIGNED-PAYLOAD';
        $stringToSign = $algorithm . "\n" . $date . "\n" . $credentialScope . "\n" . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $this->appKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $base = $this->publicBaseUrl !== '' ? $this->publicBaseUrl : 'https://' . $this->endpoint;
        return $base . $path . '?' . $canonicalQueryString . '&X-Amz-Signature=' . $signature;
    }
    public function listAllObjectKeys() {
        $keys = [];
        $continuationToken = null;
        $maxPages = 500;
        for ($page = 0; $page < $maxPages; $page++) {
            $query = 'list-type=2&max-keys=1000';
            if ($continuationToken !== null) {
                $query .= '&continuation-token=' . rawurlencode($continuationToken);
            }
            $url = "https://{$this->endpoint}/{$this->bucket}?{$query}";
            $headers = $this->signRequest('GET', $url, '');
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($httpCode < 200 || $httpCode >= 300 || !$response) {
                break;
            }
            $xml = @simplexml_load_string($response);
            if ($xml === false) break;
            if (isset($xml->Contents)) {
                foreach ($xml->Contents as $obj) {
                    $keys[] = (string)$obj->Key;
                }
            }

            $isTruncated = isset($xml->IsTruncated) && (string)$xml->IsTruncated === 'true';
            if (!$isTruncated) break;
            $continuationToken = (string)($xml->NextContinuationToken ?? '');

            if ($continuationToken === '') break;
        }
        return $keys;
    }

    public function getQuota($forceRefresh = false) {
        $db = Database::getInstance()->getPDO();

        $stmt = $db->prepare("
            SELECT total_storage, used_storage, available_storage, last_quota_check
            FROM storage_accounts
            WHERE id = ?
        ");
        $stmt->execute([$this->accountId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $total = 10 * 1024 * 1024 * 1024;
        if (!$row) {
            $used = $this->fetchRealUsedBytes();
            if ($used === null) {
                throw new Exception(
                    'Backblaze ' . $this->accountName .
                    ': impossibile verificare la quota.'
                );
            }
            $available = max(0, $total - $used);
            $insert = $db->prepare("
                INSERT INTO storage_accounts
                (id, provider, name, total_storage, used_storage, available_storage, last_quota_check)
                VALUES (?, ?, ?, ?, ?, ?, NOW())
            ");

            $insert->execute([
                $this->accountId,
                'backblaze',
                $this->accountName,
                $total,
                $used,
                $available
            ]);
            return [
                'total' => $total,
                'used' => $used,
                'available' => $available
            ];
        }
        $lastCheck = !empty($row['last_quota_check'])
            ? strtotime($row['last_quota_check'])
            : 0;
        $needsRefresh = $forceRefresh ||
            !$lastCheck ||
            (time() - $lastCheck > 3600);
        if ($needsRefresh) {
            $used = $this->fetchRealUsedBytes();
            if ($used !== null) {
                $available = max(0, $total - $used);

                $update = $db->prepare("
                    UPDATE storage_accounts
                    SET total_storage = ?,
                        used_storage = ?,
                        available_storage = ?,
                        last_quota_check = NOW()
                    WHERE id = ?
                ");
                $update->execute([
                    $total,
                    $used,
                    $available,
                    $this->accountId
                ]);
                return [
                    'total' => $total,
                    'used' => $used,
                    'available' => $available
                ];
            }
            $message = 'Backblaze ' . $this->accountName .
                ': refresh quota fallito, uso il valore in cache.';
            error_log($message);
            if (function_exists('revDbg')) {
                revDbg($message);
            }

            return [
                'total' => (int)$row['total_storage'],
                'used' => (int)$row['used_storage'],
                'available' => (int)$row['available_storage']
            ];
        }
        return [
            'total' => (int)$row['total_storage'],
            'used' => (int)$row['used_storage'],
            'available' => (int)$row['available_storage']
        ];
    }
    private function fetchRealUsedBytes() {
        try {
            $totalSize = 0;
            $keyMarker = null;
            $versionIdMarker = null;
            $maxPages = 10000;
            for ($page = 0; $page < $maxPages; $page++) {
                $params = [
                    'max-keys' => '1000',
                    'versions' => ''
                ];

                if ($keyMarker !== null && $keyMarker !== '') {
                    $params['key-marker'] = $keyMarker;
                }
                if ($versionIdMarker !== null && $versionIdMarker !== '') {
                    $params['version-id-marker'] = $versionIdMarker;
                }
                $query = $this->s3Query($params);

                $url = "https://{$this->endpoint}/{$this->bucket}?{$query}";
                $headers = $this->signRequest('GET', $url, '');
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_TIMEOUT => 60,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2
                ]);
                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                $curlErrNo = curl_errno($ch);
                curl_close($ch);
                if (
                    $curlErrNo !== 0 ||
                    $httpCode < 200 ||
                    $httpCode >= 300 ||
                    !$response
                ) {
                    $message = "Backblaze quota: errore ListObjectVersions. " .
                        "HTTP $httpCode, cURL $curlErrNo: $curlError";
                    error_log($message);
                    if (function_exists('revDbg')) {
                        revDbg($message);
                    }

                    return null;
                }
                $xml = @simplexml_load_string($response);
                if ($xml === false) {
                    error_log('Backblaze quota: risposta XML non valida.');
                    return null;
                }
                $versions = $xml->xpath('//*[local-name()="Version"]');
                if ($versions === false) {
                    error_log('Backblaze quota: impossibile leggere le versioni.');
                    return null;
                }
                foreach ($versions as $version) {
                    $size = (string)$version->Size;
                    if ($size === '' || !ctype_digit($size)) {
                        error_log('Backblaze quota: dimensione versione non valida.');
                        return null;
                    }
                    $totalSize += (int)$size;
                }
                $isTruncated =
                    (string)($xml->IsTruncated ?? 'false') === 'true';

                if (!$isTruncated) {
                    return $totalSize;
                }
                $nextKeyMarker =
                    (string)($xml->NextKeyMarker ?? '');
                $nextVersionMarker =
                    (string)($xml->NextVersionIdMarker ?? '');

                if (
                    $nextKeyMarker === '' ||
                    (
                        $nextKeyMarker === $keyMarker &&
                        $nextVersionMarker === $versionIdMarker
                    )
                ) {
                    error_log(
                        'Backblaze quota: paginazione interrotta senza marker valido.'
                    );
                    return null;
                }
                $keyMarker = $nextKeyMarker;
                $versionIdMarker = $nextVersionMarker;
            }
            error_log(
                'Backblaze quota: superato il limite massimo di pagine.'
            );
            return null;

        } catch (Throwable $e) {
            error_log(
                'Backblaze quota: ' . $e->getMessage()
            );
            return null;
        }
    }
    private function signRequest($method, $url, $body = '', $headers = []) {
        $payloadHash = hash('sha256', $body);
        return $this->signRequestWithHash(
            $method,
            $url,
            $payloadHash,
            strlen($body),
            $headers
        );
    }
    private function signRequestWithHash($method, $url, $payloadHash, $contentLength, $headers = []) {
        $parsed = parse_url($url);
        $host = $parsed['host'];
        $path = $parsed['path'] ?? '/';
        $query = isset($parsed['query']) ? $parsed['query'] : '';

        $algorithm = 'AWS4-HMAC-SHA256';
        $date = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $region = 'eu-central-003';
        $service = 's3';

        $canonicalUri = $path;
        $canonicalQueryString = $query;
        $canonicalHeaders =
            "host:" . $host . "\n" .
            "x-amz-content-sha256:" . $payloadHash . "\n" .
            "x-amz-date:" . $date . "\n";
        $signedHeaders = "host;x-amz-content-sha256;x-amz-date";
        $canonicalRequest = $method . "\n"
            . $canonicalUri . "\n"
            . $canonicalQueryString . "\n"
            . $canonicalHeaders . "\n"
            . $signedHeaders . "\n"
            . $payloadHash;
        $credentialScope =
            $dateStamp . '/' . $region . '/' . $service . '/aws4_request';
        $stringToSign = $algorithm . "\n"
            . $date . "\n"
            . $credentialScope . "\n"
            . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac(
            'sha256',
            $dateStamp,
            'AWS4' . $this->appKey,
            true
        );
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authorization = $algorithm . ' '
            . 'Credential=' . $this->keyId . '/' . $credentialScope . ', '
            . 'SignedHeaders=' . $signedHeaders . ', '
            . 'Signature=' . $signature;
        $headers['Host'] = $host;
        $headers['X-Amz-Date'] = $date;
        $headers['X-Amz-Content-Sha256'] = $payloadHash;
        $headers['Authorization'] = $authorization;
        $headers['Content-Type'] = 'application/octet-stream';
        $headers['Content-Length'] = $contentLength;
        $headerArray = [];
        foreach ($headers as $key => $value) {
            $headerArray[] = $key . ': ' . $value;
        }

        return $headerArray;
    }
    public function generatePresignedPartUrl($storagePath, $uploadId, $partNumber) {
        $method = 'PUT';
        $path = '/' . $this->bucket . '/' . $this->encodeStoragePath($storagePath);
        $algorithm = 'AWS4-HMAC-SHA256';
        $date = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $region = 'eu-central-003';
        $service = 's3';
        $expiresSeconds = 3600;
        $credentialScope = $dateStamp . '/' . $region . '/' . $service . '/aws4_request';
        $signedHeaders = 'host';
        $queryParams = [
            'X-Amz-Algorithm'     => $algorithm,
            'X-Amz-Credential'    => $this->keyId . '/' . $credentialScope,
            'X-Amz-Date'          => $date,
            'X-Amz-Expires'       => (string)$expiresSeconds,
            'X-Amz-SignedHeaders' => $signedHeaders,
            'partNumber'          => (string)$partNumber,
            'uploadId'            => $uploadId,
        ];
        ksort($queryParams);
        $canonicalQueryParts = [];
        foreach ($queryParams as $key => $value) {
            $canonicalQueryParts[] =
                rawurlencode($key) . '=' . rawurlencode($value);
        }
        $canonicalQueryString = implode('&', $canonicalQueryParts);
        $canonicalUri = $path;
        $canonicalHeaders = "host:" . $this->endpoint . "\n";
        $payloadHash = 'UNSIGNED-PAYLOAD';

        $canonicalRequest = $method . "\n"
            . $canonicalUri . "\n"
            . $canonicalQueryString . "\n"
            . $canonicalHeaders . "\n"
            . $signedHeaders . "\n"
            . $payloadHash;
        $stringToSign = $algorithm . "\n"
            . $date . "\n"
            . $credentialScope . "\n"
            . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $this->appKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $url = "https://{$this->endpoint}{$canonicalUri}?{$canonicalQueryString}"
            . "&X-Amz-Signature=" . $signature;
        return $url;
    }

    public function listUploadedParts($storagePath, $uploadId) {
        $parts = [];
        $partNumberMarker = 0;
        do {
            $query = "max-parts=1000";
            if ($partNumberMarker > 0) {
                $query .= "&part-number-marker=$partNumberMarker";
            }
            $query .= "&uploadId=" . rawurlencode($uploadId);

            $url = "https://{$this->endpoint}/{$this->bucket}/"
                . $this->encodeStoragePath($storagePath) . "?$query";
            $headers = $this->signRequest('GET', $url, '');
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErrNo = curl_errno($ch);
            $curlErrMsg = curl_error($ch);
            curl_close($ch);
            if ($curlErrNo !== 0) {
                throw new Exception(
                    "ListParts: errore di connessione cURL " .
                    "(errno $curlErrNo: $curlErrMsg)"
                );
            }
            if ($httpCode < 200 || $httpCode >= 300) {
                throw new Exception(
                    "ListParts failed: $httpCode - " .
                    substr($response, 0, 200)
                );
            }
            $xml = simplexml_load_string($response);
            $isTruncated = ((string)$xml->IsTruncated) === 'true';
            $partNumberMarker = 0;
            if (isset($xml->Part)) {
                foreach ($xml->Part as $part) {
                    $num = (int)$part->PartNumber;

                    $parts[$num] = [
                        'PartNumber' => $num,
                        'ETag' => (string)$part->ETag,
                        'Size' => (int)$part->Size,
                    ];

                    $partNumberMarker = $num;
                }
            }
        } while ($isTruncated);

        ksort($parts);
        return array_values($parts);
    }
    public function initiateMultipartUpload($storagePath) {
        $url = "https://{$this->endpoint}/{$this->bucket}/"
            . $this->encodeStoragePath($storagePath) . "?uploads=";
        $headers = $this->signRequest('POST', $url, '');

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrNo = curl_errno($ch);
        $curlErrMsg = curl_error($ch);
        curl_close($ch);
        if ($curlErrNo !== 0) {
            throw new Exception(
                "Initiate multipart: errore cURL verso $url " .
                "(errno $curlErrNo: $curlErrMsg)"
            );
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new Exception(
                "Initiate multipart failed: $httpCode - " .
                substr($response, 0, 200)
            );
        }
        $xml = simplexml_load_string($response);
        return (string)$xml->UploadId;
    }
    public function upload($localFilePath, $destinationPath) {
        $fileSize = filesize($localFilePath);

        if ($fileSize < 100 * 1024 * 1024) {
            return $this->uploadSingle($localFilePath, $destinationPath);
        }
        return $this->uploadMultipart($localFilePath, $destinationPath);
    }
    private function uploadSingle($localFilePath, $destinationPath) {
        $url = "https://{$this->endpoint}/{$this->bucket}/"
            . $this->encodeStoragePath($destinationPath);
        $fileSize = filesize($localFilePath);
        $payloadHash = hash_file('sha256', $localFilePath);
        $headers = $this->signRequestWithHash(
            'PUT',
            $url,
            $payloadHash,
            $fileSize
        );
        $fp = fopen($localFilePath, 'rb');
        if (!$fp) {
            throw new Exception(
                "Impossibile aprire il file locale: $localFilePath"
            );
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_UPLOAD, true);
        curl_setopt($ch, CURLOPT_INFILE, $fp);
        curl_setopt($ch, CURLOPT_INFILESIZE, $fileSize);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        if ($httpCode >= 200 && $httpCode < 300) {
            return ['file_id' => $destinationPath];
        }
        throw new Exception(
            "Backblaze upload failed: $httpCode - " .
            substr($response, 0, 200)
        );
    }

    private function uploadMultipart($localFilePath, $destinationPath) {
        $uploadId = $this->initiateMultipartUpload($destinationPath);
        $parts = [];
        $partNumber = 1;
        $partSize = 50 * 1024 * 1024;
        $fp = fopen($localFilePath, 'rb');

        if (!$fp) {
            throw new Exception(
                "Impossibile aprire il file locale: $localFilePath"
            );
        }

        try {
            while (!feof($fp)) {
                $data = fread($fp, $partSize);
                if ($data === false) {
                    throw new Exception(
                        "Errore di lettura durante l'upload multipart."
                    );
                }

                if ($data === '') break;
                $etag = $this->uploadPartWithRetry(
                    $destinationPath,
                    $uploadId,
                    $partNumber,
                    $data
                );
                $parts[] = [
                    'PartNumber' => $partNumber,
                    'ETag' => $etag
                ];
                $partNumber++;
            }
        } catch (Exception $e) {
            fclose($fp);

            try {
                $this->abortMultipartUpload($destinationPath, $uploadId);
            } catch (Exception $ignore) {}
            throw $e;
        }
        fclose($fp);
        return $this->completeMultipartUpload(
            $destinationPath,
            $uploadId,
            $parts
        );
    }
    public function uploadPartWithRetryPublic($storagePath, $uploadId, $partNumber, $data, $maxAttempts = 3) {
        return $this->uploadPartWithRetry(
            $storagePath,
            $uploadId,
            $partNumber,
            $data,
            $maxAttempts
        );
    }
    private function uploadPartWithRetry($storagePath, $uploadId, $partNumber, $data, $maxAttempts = 3) {
        $lastError = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return $this->uploadPart(
                    $storagePath,
                    $uploadId,
                    $partNumber,
                    $data
                );
            } catch (Exception $e) {
                $lastError = $e;
                if ($attempt < $maxAttempts) {
                    usleep(500000 * $attempt);
                }
            }
        }

        throw new Exception(
            "Upload part $partNumber fallito dopo $maxAttempts tentativi: " .
            $lastError->getMessage()
        );
    }

    public function uploadPartFromFileWithRetry($storagePath, $uploadId, $partNumber, $filePath, $maxAttempts = 3) {
        $lastError = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return $this->uploadPartFromFile(
                    $storagePath,
                    $uploadId,
                    $partNumber,
                    $filePath
                );
            } catch (Exception $e) {
                $lastError = $e;
                if ($attempt < $maxAttempts) {
                    usleep(500000 * $attempt);
                }
            }
        }

        throw new Exception(
            "Upload part $partNumber fallito dopo $maxAttempts tentativi: " .
            $lastError->getMessage()
        );
    }

    public function uploadPart($storagePath, $uploadId, $partNumber, $data) {
        $url = "https://{$this->endpoint}/{$this->bucket}/"
            . $this->encodeStoragePath($storagePath)
            . "?partNumber=$partNumber&uploadId=$uploadId";
        $headers = $this->signRequest('PUT', $url, $data);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 0);
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1024);
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, 120);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $curlErrNo = curl_errno($ch);
        $curlErrMsg = curl_error($ch);

        curl_close($ch);
        if ($curlErrNo !== 0) {
            throw new Exception(
                "Upload part $partNumber: errore cURL " .
                "(errno $curlErrNo: $curlErrMsg)"
            );
        }
        $responseHeaders = substr($response, 0, $headerSize);
        $responseBody = substr($response, $headerSize);
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new Exception(
                "Upload part $partNumber failed: $httpCode - " .
                substr($responseBody, 0, 200)
            );
        }
        $etag = $this->extractETagFromHeaders($responseHeaders);
        if (!$etag) {
            throw new Exception(
                "Upload part $partNumber: risposta senza header ETag"
            );
        }

        return $etag;
    }
    public function uploadPartFromFile($storagePath, $uploadId, $partNumber, $filePath) {
        $fileSize = filesize($filePath);

        if ($fileSize === false) {
            throw new Exception(
                "Upload part $partNumber: impossibile leggere la dimensione."
            );
        }

        $payloadHash = hash_file('sha256', $filePath);
        if ($payloadHash === false) {
            throw new Exception(
                "Upload part $partNumber: impossibile calcolare SHA-256."
            );
        }

        $url = "https://{$this->endpoint}/{$this->bucket}/"
            . $this->encodeStoragePath($storagePath)
            . "?partNumber=$partNumber&uploadId=$uploadId";
        $headers = $this->signRequestWithHash(
            'PUT',
            $url,
            $payloadHash,
            $fileSize
        );
        $fp = fopen($filePath, 'rb');
        if (!$fp) {
            throw new Exception(
                "Upload part $partNumber: impossibile aprire '$filePath'."
            );
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PUT');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_UPLOAD, true);
        curl_setopt($ch, CURLOPT_INFILE, $fp);
        curl_setopt($ch, CURLOPT_INFILESIZE, $fileSize);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 0);
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1024);
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, 120);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $curlErrNo = curl_errno($ch);
        $curlErrMsg = curl_error($ch);

        curl_close($ch);
        fclose($fp);
        if ($curlErrNo !== 0) {
            throw new Exception(
                "Upload part $partNumber: errore cURL " .
                "(errno $curlErrNo: $curlErrMsg)"
            );
        }
        $responseHeaders = substr($response, 0, $headerSize);
        $responseBody = substr($response, $headerSize);
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new Exception(
                "Upload part $partNumber failed: $httpCode - " .
                substr($responseBody, 0, 200)
            );
        }
        $etag = $this->extractETagFromHeaders($responseHeaders);
        if (!$etag) {
            throw new Exception(
                "Upload part $partNumber: risposta senza header ETag"
            );
        }

        return $etag;
    }
    private function extractETagFromHeaders($rawHeaders) {
        if (preg_match('/^ETag:\s*(.+)$/mi', $rawHeaders, $matches)) {
            return trim($matches[1]);
        }
        return null;
    }
    public function supportsDirectClientUpload() {
        return in_array((int)$this->accountId, [1, 2], true);
    }
    public function completeMultipartUpload($storagePath, $uploadId, $parts) {
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $part) {
            $xml .= '<Part><PartNumber>'
                . $part['PartNumber']
                . '</PartNumber><ETag>'
                . $part['ETag']
                . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $url = "https://{$this->endpoint}/{$this->bucket}/"
            . $this->encodeStoragePath($storagePath)
            . "?uploadId=$uploadId";

        $headers = $this->signRequest('POST', $url, $xml);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $xml);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new Exception(
                "Complete multipart failed: $httpCode - " .
                substr($response, 0, 200)
            );
        }
        return ['file_id' => $storagePath];
    }
    public function abortMultipartUpload($storagePath, $uploadId) {
        $url = "https://{$this->endpoint}/{$this->bucket}/"
            . $this->encodeStoragePath($storagePath)
            . "?uploadId=$uploadId";
        $headers = $this->signRequest('DELETE', $url, '');
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (($httpCode >= 200 && $httpCode < 300) || $httpCode === 404) {
            return true;
        }

        throw new Exception(
            "Abort multipart failed: $httpCode - " .
            substr($response, 0, 200)
        );
    }

    public function download($storagePath, $localPath, $timeoutSeconds = 0) {
        $url = "https://{$this->endpoint}/{$this->bucket}/"
            . $this->encodeStoragePath($storagePath);
        $headers = $this->signRequest('GET', $url, '');

        $tmpPath = $localPath . '.part' . uniqid();
        $fp = fopen($tmpPath, 'wb');
        if (!$fp) {
            throw new Exception(
                "Download failed: impossibile creare '$tmpPath'."
            );
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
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
            @unlink($tmpPath);

            throw new Exception(
                "Download failed: errore cURL " .
                "(errno $curlErrNo: $curlErrMsg)"
            );
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $errBody = @file_get_contents(
                $tmpPath,
                false,
                null,
                0,
                200
            );
            @unlink($tmpPath);
            throw new Exception(
                "Download failed: $httpCode - " .
                substr((string)$errBody, 0, 200)
            );
        }

        if (!rename($tmpPath, $localPath)) {
            @unlink($tmpPath);
            throw new Exception(
                "Download failed: impossibile spostare il file."
            );
        }
        return true;
    }
    private function s3Query($params) {
        ksort($params);

        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = rawurlencode($k) . '=' . rawurlencode((string)$v);
        }

        return implode('&', $parts);
    }
    private function s3Request($method, $query, $key = null) {
        $path = $key === null
            ? ''
            : '/' . $this->encodeStoragePath($key);
        $url = "https://{$this->endpoint}/{$this->bucket}"
            . $path
            . ($query !== '' ? '?' . $query : '');
        $headers = $this->signRequest($method, $url, '');

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [
            'code' => $httpCode,
            'body' => (string)$response
        ];
    }

    public function deleteByPrefix($prefix) {
        $prefix = ltrim($prefix, '/');
        $deleted = 0;
        $errors = [];

        $keyMarker = null;
        $versionMarker = null;

        for ($page = 0; $page < 200; $page++) {
            $params = [
                'versions' => '',
                'prefix' => $prefix,
                'max-keys' => 1000
            ];
            if ($keyMarker !== null) {
                $params['key-marker'] = $keyMarker;
                if ($versionMarker !== null && $versionMarker !== '') {
                    $params['version-id-marker'] = $versionMarker;
                }
            }
            $res = $this->s3Request(
                'GET',
                $this->s3Query($params)
            );
            if ($res['code'] < 200 || $res['code'] >= 300) {
                throw new Exception(
                    "Elenco versioni fallito per '$prefix': HTTP " .
                    $res['code'] . ' - ' . substr($res['body'], 0, 200)
                );
            }
            $xml = @simplexml_load_string($res['body']);
            if ($xml === false) {
                throw new Exception(
                    "Risposta elenco versioni non valida per '$prefix'"
                );
            }

            $entries = [];
            foreach (['Version', 'DeleteMarker'] as $tag) {
                if (!isset($xml->$tag)) continue;
                foreach ($xml->$tag as $v) {
                    $entries[] = [
                        (string)$v->Key,
                        (string)$v->VersionId
                    ];
                }
            }
            foreach ($entries as $entry) {
                $q = $entry[1] !== ''
                    ? $this->s3Query(['versionId' => $entry[1]])
                    : '';
                $del = $this->s3Request(
                    'DELETE',
                    $q,
                    $entry[0]
                );

                if (
                    ($del['code'] >= 200 && $del['code'] < 300) ||
                    $del['code'] === 404
                ) {
                    $deleted++;
                } else {
                    $errors[] = $entry[0] . ': HTTP ' . $del['code'];
                }
            }
            $truncated =
                isset($xml->IsTruncated) &&
                (string)$xml->IsTruncated === 'true';
            if (!$truncated) break;

            $keyMarker = (string)($xml->NextKeyMarker ?? '');
            $versionMarker = (string)($xml->NextVersionIdMarker ?? '');
            if ($keyMarker === '') break;
        }

        $res = $this->s3Request(
            'GET',
            $this->s3Query([
                'uploads' => '',
                'prefix' => $prefix
            ])
        );
        if ($res['code'] >= 200 && $res['code'] < 300) {
            $xml = @simplexml_load_string($res['body']);
            if ($xml !== false && isset($xml->Upload)) {
                foreach ($xml->Upload as $u) {
                    try {
                        $this->abortMultipartUpload(
                            (string)$u->Key,
                            (string)$u->UploadId
                        );
                    } catch (Exception $e) {
                        $errors[] =
                            (string)$u->Key . ': ' . $e->getMessage();
                    }
                }
            }
        }
        if (!empty($errors)) {
            throw new Exception(
                "Eliminazione prefisso '$prefix' incompleta (" .
                $deleted . " eliminati): " .
                implode('; ', array_slice($errors, 0, 5))
            );
        }
        return $deleted;
    }
    public function delete($storagePath) {
        $encodedPath = $this->encodeStoragePath($storagePath);
        $baseUrl = "https://{$this->endpoint}/{$this->bucket}";
        $versionIds = $this->listObjectVersionIds($storagePath);

        if (empty($versionIds)) {
            $url = "$baseUrl/$encodedPath";
            $headers = $this->signRequest('DELETE', $url, '');

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($httpCode >= 200 && $httpCode < 300) {
                return true;
            }

            throw new Exception(
                "Delete failed: $httpCode - " .
                substr($response, 0, 200)
            );
        }

        $lastError = null;
        $anySuccess = false;
        foreach ($versionIds as $versionId) {
            $url = "$baseUrl/$encodedPath?versionId="
                . rawurlencode($versionId);
            $headers = $this->signRequest('DELETE', $url, '');

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($httpCode >= 200 && $httpCode < 300) {
                $anySuccess = true;
            } else {
                $lastError =
                    "HTTP $httpCode - " . substr((string)$response, 0, 200);
            }
        }
        if ($anySuccess) {
            return true;
        }
        throw new Exception(
            "Delete (tutte le versioni) fallito per '$storagePath': " .
            ($lastError ?? 'nessuna versione cancellata con successo')
        );
    }

    private function listObjectVersionIds($storagePath) {
        $query = 'versions&prefix='
            . rawurlencode(ltrim($storagePath, '/'))
            . '&max-keys=1000';
        $url = "https://{$this->endpoint}/{$this->bucket}?{$query}";
        $headers = $this->signRequest('GET', $url, '');
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($httpCode < 200 || $httpCode >= 300 || !$response) {
            return [];
        }

        $xml = @simplexml_load_string($response);

        if ($xml === false) {
            return [];
        }

        $versionIds = [];
        $targetKey = ltrim($storagePath, '/');
        foreach (['Version', 'DeleteMarker'] as $tag) {
            if (!isset($xml->$tag)) continue;

            foreach ($xml->$tag as $v) {
                $key = (string)$v->Key;

                if ($key === $targetKey) {
                    $versionIds[] = (string)$v->VersionId;
                }
            }
        }

        return $versionIds;
    }
}