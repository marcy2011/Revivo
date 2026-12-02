<?php
interface StorageProviderInterface {
    public function upload($localFilePath, $destinationPath);
    public function download($storagePath, $localPath);
    public function delete($storagePath);
    public function getQuota($forceRefresh = false);
    public function getProviderName();
    public function getAccountId();
    public function getAccountName();
    public function getPriority();
}
