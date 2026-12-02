<?php
require_once __DIR__ . '/providers/StorageProviderInterface.php';
require_once __DIR__ . '/providers/BackblazeProvider.php';
require_once __DIR__ . '/providers/PatrinsProvider.php';
require_once __DIR__ . '/Database.php';

class StorageManager {
    private $config;
    private $db;
    private $providers = [];

    public function __construct($config) {
        $this->config = $config;
        $this->db = Database::getInstance()->getPDO();
        $this->initProviders();
    }

    private function dbg($m) {
        error_log($m);
        if (function_exists('revDbg')) { revDbg($m); }
    }

    private function initProviders() {
        foreach ($this->config['accounts'] as $account) {
            if (!$account['enabled']) continue;
            $providerClass = ucfirst($account['provider']) . 'Provider';
            if (class_exists($providerClass)) {
                $this->providers[] = new $providerClass($account);
            }
        }
    }

    private function capFlagFile() {
        $dir = function_exists('revivoTempDir') ? revivoTempDir() : sys_get_temp_dir();
        return rtrim($dir, '/') . '/storage_capped_accounts.json';
    }

    private function readCapFlags() {
        $f = $this->capFlagFile();
        if (!is_file($f)) return [];
        $data = json_decode(@file_get_contents($f), true);
        if (!is_array($data)) return [];
        $now = time();
        foreach ($data as $id => $until) {
            if ((int)$until <= $now) unset($data[$id]);
        }
        return $data;
    }

    public function markAccountCapped($accountId) {
        $flags = $this->readCapFlags();
        $reset = new DateTime('tomorrow midnight', new DateTimeZone('America/Los_Angeles'));
        $flags[(string)$accountId] = $reset->getTimestamp();
        @file_put_contents($this->capFlagFile(), json_encode($flags), LOCK_EX);
    }

    public function clearAccountCapped($accountId) {
        $flags = $this->readCapFlags();
        unset($flags[(string)$accountId]);
        @file_put_contents($this->capFlagFile(), json_encode($flags), LOCK_EX);
    }

    public function isAccountCapped($accountId) {
        $flags = $this->readCapFlags();
        return isset($flags[(string)$accountId]);
    }

    private function sortProvidersForMedia($providers) {
        usort($providers, function($a, $b) {
            $aIsDirect = method_exists($a, 'supportsDirectClientUpload') && $a->supportsDirectClientUpload();
            $bIsDirect = method_exists($b, 'supportsDirectClientUpload') && $b->supportsDirectClientUpload();
            if ($aIsDirect !== $bIsDirect) {
                return $aIsDirect ? -1 : 1;
            }
            return $a->getPriority() <=> $b->getPriority();
        });
        return $providers;
    }

public function selectProviderForSize($fileSize) {
    $candidates = $this->getProvidersForSize($fileSize);
    return $candidates[0] ?? null;
}

public function getProvidersForSize($fileSize, $requireRemoteRead = false, $limit = 3) {
    $sorted = $this->providers;
    usort($sorted, function($a, $b) {
        $aIsDirect = method_exists($a, 'supportsDirectClientUpload') && $a->supportsDirectClientUpload();
        $bIsDirect = method_exists($b, 'supportsDirectClientUpload') && $b->supportsDirectClientUpload();
        if ($aIsDirect !== $bIsDirect) {
            return $aIsDirect ? 1 : -1;
        }
        return $a->getPriority() <=> $b->getPriority();
    });
    $candidates = [];
    foreach ($sorted as $provider) {
        if ($this->isAccountCapped($provider->getAccountId())) {
            $this->dbg('StorageManager: ' . $provider->getAccountName() . ' saltato (segnato come pieno/cap fino a mezzanotte PT)');
            continue;
        }
        if ($requireRemoteRead && !$this->providerSupportsRemoteRead($provider)) {
            continue;
        }
        // Usa la quota in cache: il refresh forzato elenca l'intero bucket ed e' lento.
        $t0 = microtime(true);
        try {
            $quota = $provider->getQuota(false);
        } catch (Exception $e) {
            $this->dbg('StorageManager: quota ' . $provider->getAccountName() . ' non disponibile (' . round(microtime(true) - $t0, 1) . 's): ' . $e->getMessage());
            continue;
        }
        $available = $quota['available'] ?? 0;
        $this->dbg('StorageManager: ' . $provider->getAccountName() . ' disponibile (da DB) ' . round($available / 1073741824, 2) . ' GB, richiesti ' . round($fileSize / 1073741824, 2) . ' GB + margine');
        if ($available - $this->config['safety_margin'] >= $fileSize) {
            $candidates[] = $provider;
            if ($limit && count($candidates) >= $limit) {
                break;
            }
        }
    }
    return $candidates;
}

private function providerSupportsRemoteRead($provider) {
    if (!method_exists($provider, 'getDirectReadUrl') || !method_exists($provider, 'getReadAuthHeaderForDirectRead')) {
        return false;
    }
    if (method_exists($provider, 'getProviderName') && $provider->getProviderName() === 'patrins') {
        return false;
    }
    return true;
}

public function getDirectUploadProvidersForSize($fileSize, $requireRemoteRead = false, $limit = 3) {
    $candidates = [];
    foreach ($this->providers as $provider) {
        if (!method_exists($provider, 'supportsDirectClientUpload') || !$provider->supportsDirectClientUpload()) {
            continue;
        }
        if ($this->isAccountCapped($provider->getAccountId())) {
            $this->dbg('StorageManager: ' . $provider->getAccountName() . ' saltato (segnato come pieno/cap fino a mezzanotte PT)');
            continue;
        }
        if ($requireRemoteRead && !$this->providerSupportsRemoteRead($provider)) {
            continue;
        }
        // Usa la quota in cache: il refresh forzato elenca l'intero bucket ed e' lento.
        $t0 = microtime(true);
        try {
            $quota = $provider->getQuota(false);
        } catch (Exception $e) {
            $this->dbg('StorageManager: quota ' . $provider->getAccountName() . ' non disponibile (' . round(microtime(true) - $t0, 1) . 's): ' . $e->getMessage());
            continue;
        }
        $available = $quota['available'] ?? 0;
        $this->dbg('StorageManager: ' . $provider->getAccountName() . ' disponibile (da DB) ' . round($available / 1073741824, 2) . ' GB, richiesti ' . round($fileSize / 1073741824, 2) . ' GB + margine');
        if ($available - $this->config['safety_margin'] >= $fileSize) {
            $candidates[] = $provider;
            if ($limit && count($candidates) >= $limit) {
                break;
            }
        }
    }
    usort($candidates, function($a, $b) {
        return $a->getPriority() <=> $b->getPriority();
    });
    return $candidates;
}

public function getProviderById($accountId) {
    foreach ($this->providers as $p) {
        if ($p->getAccountId() == $accountId) {
            return $p;
        }
    }
    return null;
}

public function getMediaUploadCandidates($fileSize, $fallbackProvider = null) {
    $sorted = $this->sortProvidersForMedia($this->providers);

    $candidates = [];
    foreach ($sorted as $provider) {
        if ($this->isAccountCapped($provider->getAccountId())) {
            continue;
        }
        try {
            $quota = $provider->getQuota(false);
        } catch (Exception $e) {
            continue;
        }
        $available = $quota['available'] ?? 0;
        if ($available - $this->config['safety_margin'] >= $fileSize) {
            $candidates[] = $provider;
        }
    }

    if ($fallbackProvider) {
        $already = false;
        foreach ($candidates as $c) {
            if ($c->getAccountId() == $fallbackProvider->getAccountId()) {
                $already = true;
                break;
            }
        }
        if (!$already) {
            $candidates[] = $fallbackProvider;
        }
    }
    return $candidates;
}

public function deleteChatStorage($userId, $chatId) {
    $prefix = 'users/' . $userId . '/chats/' . $chatId . '/';
    $errors = [];
    foreach ($this->providers as $p) {
        if (!method_exists($p, 'deleteByPrefix')) continue;
        try {
            $p->deleteByPrefix($prefix);
        } catch (Exception $e) {
            $errors[] = $p->getProviderName() . '#' . $p->getAccountId() . ': ' . $e->getMessage();
        }
    }
    return $errors;
}

    public function getAlternativeRemoteReadProvider($excludeAccountId, $fileSize) {
        $candidates = $this->getProvidersForSize($fileSize, true);
        foreach ($candidates as $provider) {
            if ($provider->getAccountId() == $excludeAccountId) {
                continue;
            }
            return $provider;
        }
        return null;
    }

    public function uploadWithFallback($localFilePath, $destinationPath, $chatId, $userId = null) {
        static $quotaCache = [];
        $lastError = null;
        $fileSize = filesize($localFilePath);

        $sorted = $this->sortProvidersForMedia($this->providers);

        foreach ($sorted as $provider) {
            if ($this->isAccountCapped($provider->getAccountId())) {
                continue;
            }
            $uploadAttempted = false;
            try {
                $cacheKey = $provider->getProviderName() . ':' . $provider->getAccountId();
                if (!isset($quotaCache[$cacheKey])) {
                    $quotaCache[$cacheKey] = $provider->getQuota(true);
                }
                $quota = $quotaCache[$cacheKey];
                $available = $quota['available'] ?? 0;
                if ($available - $this->config['safety_margin'] < $fileSize) {
                    continue;
                }
                $uploadAttempted = true;
                $result = $provider->upload($localFilePath, $destinationPath);
                if ($result) {
                    $quotaCache[$cacheKey]['available'] = max(0, $available - $fileSize);
                    $quotaCache[$cacheKey]['used'] = ($quota['used'] ?? 0) + $fileSize;
                    $stmt = $this->db->prepare("
                        INSERT INTO uploaded_files 
                        (chat_id, user_id, original_filename, size, provider, storage_account_id, storage_path, storage_file_id, upload_status)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'uploaded')
                    ");
                    $stmt->execute([
                        $chatId,
                        $userId,
                        basename($localFilePath),
                        $fileSize,
                        $provider->getProviderName(),
                        $provider->getAccountId(),
                        $destinationPath,
                        $result['file_id'] ?? null
                    ]);
                    return [
                        'success' => true,
                        'provider' => $provider->getProviderName(),
                        'storage_account_id' => $provider->getAccountId(),
                        'storage_path' => $destinationPath,
                        'storage_file_id' => $result['file_id'] ?? null
                    ];
                }
            } catch (Exception $e) {
                $lastError = $e->getMessage();
                
                if ($uploadAttempted) {
                    try {
                        $provider->delete($destinationPath);
                    } catch (Exception $ignore) {}
                }
                continue;
            }
        }
        throw new Exception('Upload fallito su tutti i provider. Ultimo errore: ' . $lastError);
    }

    public function downloadFile($storageAccountId, $storagePath, $localPath) {
        $provider = $this->getProviderById($storageAccountId);
        if (!$provider) {
            throw new Exception('Provider non trovato per ID ' . $storageAccountId);
        }
        return $provider->download($storagePath, $localPath);
    }

    public function getAllProvidersStatus() {
        $status = [];
        foreach ($this->providers as $p) {
            try {
                $quota = $p->getQuota(false);
            } catch (Exception $e) {
                $quota = ['total' => 0, 'used' => 0, 'available' => 0];
            }
            $status[] = [
                'id'       => $p->getAccountId(),
                'name'     => $p->getAccountName(),
                'provider' => $p->getProviderName(),
                'priority' => $p->getPriority(),
                'enabled'  => true,
                'total'    => $quota['total'] ?? 0,
                'used'     => $quota['used'] ?? 0,
                'available'=> $quota['available'] ?? 0,
            ];
        }
        return $status;
    }
}