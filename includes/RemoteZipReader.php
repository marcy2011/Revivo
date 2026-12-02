<?php
class RemoteZipException extends Exception {}

class RemoteZipReader {
    private $url;
    private $authHeadersProvider;
    private $fileSize;
    private $centralDirectory = null; 

    public function __construct($url, $authHeadersProvider = null) {
        if (PHP_INT_SIZE < 8) {
            throw new RemoteZipException('Questo server PHP e\' a 32 bit (PHP_INT_SIZE=' . PHP_INT_SIZE . '): non puo\' gestire correttamente file ZIP di grandi dimensioni (>2GB). Serve un hosting con PHP a 64 bit.');
        }
        $this->url = $url;
        $this->authHeadersProvider = $authHeadersProvider;
    }

    private static function readUInt64LE($bytes) {
        $parts = unpack('Vlow/Vhigh', $bytes);
        return $parts['low'] + ($parts['high'] << 32);
    }

    private function fetchRange($start, $length) {
        $end = $start + $length - 1;
        $maxAttempts = 3;
        $lastHttpCode = 0;
        $lastErrMsg = '';
        $lastBody = '';
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $rangeHeader = 'Range: bytes=' . $start . '-' . $end;
            $ch = curl_init($this->url);
            $headers = [$rangeHeader];
            if ($this->authHeadersProvider) {
                $headers = array_merge($headers, call_user_func($this->authHeadersProvider, 'GET', $start, $end));
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            $data = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errNo = curl_errno($ch);
            $errMsg = curl_error($ch);
            curl_close($ch);

            if ($errNo === 0 && $httpCode === 206) {
                return $data;
            }

            $lastHttpCode = $httpCode;
            $lastErrMsg = $errMsg;
            $lastBody = is_string($data) ? substr($data, 0, 500) : '';

            $isRetryable = ($errNo !== 0) || in_array($httpCode, [403, 425, 429, 500, 502, 503, 504], true);
            if (!$isRetryable || $attempt === $maxAttempts) {
                break;
            }
            usleep(300000 * $attempt);
        }

        if ($lastHttpCode === 0) {
            throw new RemoteZipException("Errore di rete durante la lettura remota (range $start-$end): $lastErrMsg");
        }
        $bodyInfo = $lastBody !== '' ? " Risposta del server: " . $lastBody : '';
        throw new RemoteZipException("Il server di storage non ha risposto con 206 Partial Content per la Range request (range $start-$end): HTTP $lastHttpCode.$bodyInfo Il download parziale via Range potrebbe non essere supportato su questo file/provider.");
    }

    private function fetchFileSize() {
        $maxAttempts = 3;
        $lastHttpCode = 0;
        $lastBody = '';
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $ch = curl_init($this->url);
            $headers = [];
            if ($this->authHeadersProvider) {
                $headers = call_user_func($this->authHeadersProvider, 'HEAD', null, null);
            }
            if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_NOBODY, true);
            curl_setopt($ch, CURLOPT_HEADER, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $size = curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
            curl_close($ch);

            if ($httpCode >= 200 && $httpCode < 300) {
                if ($size === null || $size < 0) {
                    throw new RemoteZipException('Impossibile determinare la dimensione del file remoto (Content-Length assente).');
                }
                return (int)$size;
            }

            $lastHttpCode = $httpCode;
            $lastBody = trim((string)$response);
            $isRetryable = in_array($httpCode, [403, 425, 429, 500, 502, 503, 504], true);
            if (!$isRetryable || $attempt === $maxAttempts) {
                break;
            }
            usleep(300000 * $attempt);
        }

        if ($lastHttpCode === 403) {
            $ch2 = curl_init($this->url);
            $headers2 = [];
            if ($this->authHeadersProvider) {
                $headers2 = call_user_func($this->authHeadersProvider, 'GET', null, null);
            }
            if ($headers2) curl_setopt($ch2, CURLOPT_HTTPHEADER, $headers2);
            $responseHeaders = '';
            curl_setopt($ch2, CURLOPT_HEADERFUNCTION, function ($curl, $headerLine) use (&$responseHeaders) {
                $responseHeaders .= $headerLine;
                return strlen($headerLine);
            });
            curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch2, CURLOPT_TIMEOUT, 30);
            curl_setopt($ch2, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch2, CURLOPT_RANGE, '0-0');
            $body2 = curl_exec($ch2);
            $code2 = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
            curl_close($ch2);

            if ($code2 === 206 && preg_match('/^Content-Range:\s*bytes\s+\d+-\d+\/(\d+)\s*$/mi', $responseHeaders, $matches)) {
                return (int)$matches[1];
            }
            $lastBody = trim((string)$body2) . " [retry GET Range 0-0: HTTP $code2]";
        }

        throw new RemoteZipException("Impossibile determinare la dimensione del file remoto: HTTP $lastHttpCode. Risposta del server di storage: " . substr($lastBody, 0, 500));
    }

    public function primeFileSize() {
        if ($this->fileSize === null) {
            $this->fileSize = $this->fetchFileSize();
        }
        return $this->fileSize;
    }

    public function readRangePublic($start, $length) {
        return $this->fetchRange($start, $length);
    }

    public function readCentralDirectory() {
        if ($this->centralDirectory !== null) return $this->centralDirectory;

        $t0 = microtime(true);
        $this->fileSize = $this->fetchFileSize();
        error_log("RemoteZipReader: dimensione file remoto = {$this->fileSize} bytes (" . round(microtime(true) - $t0, 2) . "s)");

        $tailSize = min($this->fileSize, 128 * 1024);
        $tailStart = $this->fileSize - $tailSize;
        $t0 = microtime(true);
        $tail = $this->fetchRange($tailStart, $tailSize);
        error_log("RemoteZipReader: tail letto (" . round(microtime(true) - $t0, 2) . "s)");

        $eocdSig = "\x50\x4b\x05\x06";
        $eocdPos = strrpos($tail, $eocdSig);
        if ($eocdPos === false) {
            throw new RemoteZipException('EOCD (End Of Central Directory) non trovata: il file potrebbe non essere uno ZIP valido, oppure ha un commento molto lungo (>128KB).');
        }

        $eocd = substr($tail, $eocdPos, 22);
        $fields = unpack('Vsig/vdisk/vcdDisk/ventriesDisk/ventriesTotal/VcdSize/VcdOffset/vcommentLen', $eocd);

        $cdOffset = $fields['cdOffset'];
        $cdSize = $fields['cdSize'];
        $entriesTotal = $fields['entriesTotal'];

        $needsZip64 = ($cdOffset === 0xFFFFFFFF || $cdSize === 0xFFFFFFFF || $entriesTotal === 0xFFFF);
        if ($needsZip64) {
            list($cdOffset, $cdSize, $entriesTotal) = $this->readZip64Eocd($tail, $eocdPos, $tailStart);
            error_log("RemoteZipReader: ZIP64 rilevato, cdOffset=$cdOffset cdSize=$cdSize entriesTotal=$entriesTotal");
        }

        if ($cdSize <= 0 || $cdOffset < 0 || $cdOffset >= $this->fileSize) {
            throw new RemoteZipException("Central Directory non valida (offset=$cdOffset, size=$cdSize).");
        }

        $t0 = microtime(true);
        $cdData = $this->fetchRange($cdOffset, $cdSize);
        error_log("RemoteZipReader: Central Directory scaricata ($cdSize bytes) in " . round(microtime(true) - $t0, 2) . "s");
        $entries = $this->parseCentralDirectoryEntries($cdData, $entriesTotal);

        $this->centralDirectory = $entries;
        return $entries;
    }

    private function readZip64Eocd($tail, $eocdPos, $tailStart) {
        $locatorSize = 20;
        $locatorPosInTail = $eocdPos - $locatorSize;
        if ($locatorPosInTail < 0) {
            $locatorAbsPos = $tailStart + $eocdPos - $locatorSize;
            $locatorData = $this->fetchRange($locatorAbsPos, $locatorSize);
        } else {
            $locatorData = substr($tail, $locatorPosInTail, $locatorSize);
        }

        $locSig = substr($locatorData, 0, 4);
        if ($locSig !== "\x50\x4b\x06\x07") {
            throw new RemoteZipException('ZIP64 End Of Central Directory Locator non trovato dove atteso: archivio ZIP64 non standard o corrotto.');
        }
        $locFields = unpack('Vsig/Vdisk', substr($locatorData, 0, 8));
        $zip64EocdOffset = self::readUInt64LE(substr($locatorData, 8, 8));

        $zip64EocdData = $this->fetchRange($zip64EocdOffset, 56);
        $zSig = substr($zip64EocdData, 0, 4);
        if ($zSig !== "\x50\x4b\x06\x06") {
            throw new RemoteZipException('ZIP64 End Of Central Directory Record non trovato dove indicato dal locator: archivio ZIP64 non standard o corrotto.');
        }
        $body = substr($zip64EocdData, 4);
        $verFields = unpack('vverMadeBy/vverNeeded/Vdisk/VdiskCd', substr($body, 8, 12));
        $entriesTotal = self::readUInt64LE(substr($body, 20 + 8, 8));
        $cdSize = self::readUInt64LE(substr($body, 20 + 16, 8));
        $cdOffset = self::readUInt64LE(substr($body, 20 + 24, 8));

        return [(int)$cdOffset, (int)$cdSize, (int)$entriesTotal];
    }

    private function parseCentralDirectoryEntries($cdData, $expectedCount) {
        $entries = [];
        $pos = 0;
        $len = strlen($cdData);
        $sig = "\x50\x4b\x01\x02";

        while ($pos < $len) {
            if (substr($cdData, $pos, 4) !== $sig) {
                break;
            }
            $fixed = unpack(
                'Vsig/vverMadeBy/vverNeeded/vflags/vmethod/vmodTime/vmodDate/' .
                'Vcrc32/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/' .
                'vdiskStart/vintAttrs/VextAttrs/VlocalHeaderOffset',
                substr($cdData, $pos, 46)
            );

            $nameLen = $fixed['nameLen'];
            $extraLen = $fixed['extraLen'];
            $commentLen = $fixed['commentLen'];
            $name = substr($cdData, $pos + 46, $nameLen);

            $compSize = $fixed['compSize'];
            $uncompSize = $fixed['uncompSize'];
            $localHeaderOffset = $fixed['localHeaderOffset'];

            if ($compSize === 0xFFFFFFFF || $uncompSize === 0xFFFFFFFF || $localHeaderOffset === 0xFFFFFFFF) {
                $extraData = substr($cdData, $pos + 46 + $nameLen, $extraLen);
                $zip64Fields = $this->parseZip64ExtraField($extraData, $uncompSize === 0xFFFFFFFF, $compSize === 0xFFFFFFFF, $localHeaderOffset === 0xFFFFFFFF);
                if (isset($zip64Fields['uncompSize'])) $uncompSize = $zip64Fields['uncompSize'];
                if (isset($zip64Fields['compSize'])) $compSize = $zip64Fields['compSize'];
                if (isset($zip64Fields['localHeaderOffset'])) $localHeaderOffset = $zip64Fields['localHeaderOffset'];
            }

            if (substr($name, -1) !== '/') {
                $entries[] = [
                    'name' => $name,
                    'compression_method' => $fixed['method'],
                    'compressed_size' => $compSize,
                    'uncompressed_size' => $uncompSize,
                    'local_header_offset' => $localHeaderOffset,
                    'crc32' => $fixed['crc32'],
                ];
            }

            $pos += 46 + $nameLen + $extraLen + $commentLen;
        }

        return $entries;
    }

    private function parseZip64ExtraField($extraData, $needUncomp, $needComp, $needOffset) {
        $result = [];
        $pos = 0;
        $len = strlen($extraData);
        while ($pos + 4 <= $len) {
            $header = unpack('vid/vsize', substr($extraData, $pos, 4));
            $id = $header['id'];
            $size = $header['size'];
            $blockData = substr($extraData, $pos + 4, $size);
            if ($id === 0x0001) {
                $offsetInBlock = 0;
                if ($needUncomp && $offsetInBlock + 8 <= $size) {
                    $result['uncompSize'] = self::readUInt64LE(substr($blockData, $offsetInBlock, 8));
                    $offsetInBlock += 8;
                }
                if ($needComp && $offsetInBlock + 8 <= $size) {
                    $result['compSize'] = self::readUInt64LE(substr($blockData, $offsetInBlock, 8));
                    $offsetInBlock += 8;
                }
                if ($needOffset && $offsetInBlock + 8 <= $size) {
                    $result['localHeaderOffset'] = self::readUInt64LE(substr($blockData, $offsetInBlock, 8));
                    $offsetInBlock += 8;
                }
                break;
            }
            $pos += 4 + $size;
        }
        return $result;
    }

    public function readEntry($entry) {
        $compSize = $entry['compressed_size'];
        if ($compSize <= 0) {
            return '';
        }

        $probeMargin = 30 + 512;
        $combinedLen = $probeMargin + $compSize;
        if ($this->fileSize) {
            $remaining = $this->fileSize - $entry['local_header_offset'];
            $combinedLen = min($combinedLen, max(30, $remaining));
        }

        $combined = $this->fetchRange($entry['local_header_offset'], $combinedLen);
        $sig = substr($combined, 0, 4);
        if ($sig !== "\x50\x4b\x03\x04") {
            throw new RemoteZipException("Local File Header non valido per '{$entry['name']}' (offset {$entry['local_header_offset']}): firma inattesa.");
        }
        $localFixed = unpack('Vsig/vverNeeded/vflags/vmethod/vmodTime/vmodDate/Vcrc32/VcompSize/VuncompSize/vnameLen/vextraLen', substr($combined, 0, 30));
        $headerLen = 30 + $localFixed['nameLen'] + $localFixed['extraLen'];
        $dataStart = $entry['local_header_offset'] + $headerLen;

        if ($headerLen + $compSize <= strlen($combined)) {
            $rawData = substr($combined, $headerLen, $compSize);
        } else {
            $rawData = substr($combined, $headerLen);
            $missing = $compSize - strlen($rawData);
            if ($missing > 0) {
                $rawData .= $this->fetchRange($dataStart + strlen($rawData), $missing);
            }
        }

        switch ($entry['compression_method']) {
            case 0: 
                return $rawData;
            case 8: 
                $result = @gzinflate($rawData);
                if ($result === false) {
                    throw new RemoteZipException("Impossibile decomprimere '{$entry['name']}': dati DEFLATE non validi.");
                }
                return $result;
            default:
                throw new RemoteZipException("Metodo di compressione non supportato ({$entry['compression_method']}) per '{$entry['name']}'. Sono supportati solo STORE e DEFLATE.");
        }
    }

    private function computeDataStart($entry) {
        $maxProbeLen = 30 + 512;
        if ($this->fileSize) {
            $remaining = $this->fileSize - $entry['local_header_offset'];
            $maxProbeLen = min($maxProbeLen, max(30, $remaining));
        }
        $headerProbe = $this->fetchRange($entry['local_header_offset'], $maxProbeLen);
        $sig = substr($headerProbe, 0, 4);
        if ($sig !== "\x50\x4b\x03\x04") {
            throw new RemoteZipException("Local File Header non valido per '{$entry['name']}' (offset {$entry['local_header_offset']}): firma inattesa.");
        }
        $localFixed = unpack('Vsig/vverNeeded/vflags/vmethod/vmodTime/vmodDate/Vcrc32/VcompSize/VuncompSize/vnameLen/vextraLen', substr($headerProbe, 0, 30));
        return $entry['local_header_offset'] + 30 + $localFixed['nameLen'] + $localFixed['extraLen'];
    }

    private function fetchRangeToFile($start, $length, $destPath) {
        $end = $start + $length - 1;
        $maxAttempts = 3;
        $lastHttpCode = 0;
        $lastErrMsg = '';
        $lastBody = '';
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $rangeHeader = 'Range: bytes=' . $start . '-' . $end;
            $fp = fopen($destPath, 'wb');
            if (!$fp) {
                throw new RemoteZipException("Impossibile aprire il file temporaneo per la scrittura: $destPath");
            }
            $ch = curl_init($this->url);
            $headers = [$rangeHeader];
            if ($this->authHeadersProvider) {
                $headers = array_merge($headers, call_user_func($this->authHeadersProvider, 'GET', $start, $end));
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_FILE, $fp);
            curl_setopt($ch, CURLOPT_TIMEOUT, 300);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            $ok = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errNo = curl_errno($ch);
            $errMsg = curl_error($ch);
            curl_close($ch);
            fclose($fp);

            if ($errNo === 0 && $httpCode === 206) {
                return true;
            }

            if ($errNo === 0 && $httpCode > 0) {
                $lastBody = (string)@file_get_contents($destPath, false, null, 0, 500);
            }
            @unlink($destPath);
            $lastHttpCode = $httpCode;
            $lastErrMsg = $errMsg;

            $isRetryable = ($errNo !== 0) || in_array($httpCode, [403, 425, 429, 500, 502, 503, 504], true);
            if (!$isRetryable || $attempt === $maxAttempts) {
                break;
            }
            usleep(300000 * $attempt);
        }

        if ($lastHttpCode === 0) {
            throw new RemoteZipException("Errore di rete durante la lettura remota su file (range $start-$end): $lastErrMsg");
        }
        $bodyInfo = $lastBody !== '' ? " Risposta del server: " . $lastBody : '';
        throw new RemoteZipException("Il server di storage non ha risposto con 206 Partial Content per la Range request su file (range $start-$end): HTTP $lastHttpCode.$bodyInfo");
    }

    const COMBINED_FETCH_MAX_BYTES = 8 * 1024 * 1024; 

    public function readEntryToFile($entry, $destPath) {
        $compSize = $entry['compressed_size'];

        if ($compSize <= 0) {
            file_put_contents($destPath, '');
            return true;
        }

        if ($compSize <= self::COMBINED_FETCH_MAX_BYTES) {
            $rawData = $this->readEntry($entry);
            switch ($entry['compression_method']) {
                case 0:
                    file_put_contents($destPath, $rawData);
                    return true;
                case 8:
                    file_put_contents($destPath, $rawData);
                    return true;
                default:
                    throw new RemoteZipException("Metodo di compressione non supportato ({$entry['compression_method']}) per '{$entry['name']}'. Sono supportati solo STORE e DEFLATE.");
            }
        }

        $dataStart = $this->computeDataStart($entry);

        switch ($entry['compression_method']) {
            case 0:
                $this->fetchRangeToFile($dataStart, $compSize, $destPath);
                return true;
            case 8:
                $tmpRaw = $destPath . '.raw';
                $this->fetchRangeToFile($dataStart, $compSize, $tmpRaw);

                $in = fopen($tmpRaw, 'rb');
                if (!$in) {
                    @unlink($tmpRaw);
                    throw new RemoteZipException("Impossibile leggere il file temporaneo compresso per '{$entry['name']}'.");
                }
                stream_filter_append($in, 'zlib.inflate', STREAM_FILTER_READ, ['window' => -15]);
                $out = fopen($destPath, 'wb');
                if (!$out) {
                    fclose($in);
                    @unlink($tmpRaw);
                    throw new RemoteZipException("Impossibile aprire il file di destinazione per '{$entry['name']}'.");
                }
                $copyOk = stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                @unlink($tmpRaw);
                if ($copyOk === false) {
                    @unlink($destPath);
                    throw new RemoteZipException("Impossibile decomprimere '{$entry['name']}': dati DEFLATE non validi (streaming).");
                }
                return true;
            default:
                throw new RemoteZipException("Metodo di compressione non supportato ({$entry['compression_method']}) per '{$entry['name']}'. Sono supportati solo STORE e DEFLATE.");
        }
    }
}
