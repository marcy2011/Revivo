<?php

class RecallText
{
    const STOP = 'a ad al allo alla alle ai agli anche che chi ci come con col cosa cui da dal dallo dalla dei del dello della delle degli di dove e ed era ero ho ha hai hanno ma mi mia mie miei mio ne nei nel nello nella nelle negli no non o per pero piu poi quale quali quando quanto questa questo questi queste quello quella quelli quelle qui se si sia sono su sul sullo sulla sulle sui sugli ti tra fra tu un uno una lo la le li gli il i l c d s t v me te noi voi loro lui lei suo sua suoi sue tuo tua tuoi tue nostro nostra vostro vostra ora gia ecco cio cosi allora ancora anzi dopo prima mentre molto tanto tutto tutti tutta tutte sto sta stai stanno sei siamo siete ero eri eravamo erano fa fai fanno faccio avevo aveva avevi avevamo avevano ebbe sara saro sarebbe avere essere stato stata stati state http https www com the and of to in is it you that was for on are with as at be this have from or an';

    const QUERY_STOP = 'trova trovami cerca cercami cercare mostra mostrami messaggi messaggio chat conversazione conversazioni parlato parlati parlato detto disse dissi dicevo diceva aveva avevo abbiamo ricordi ricordo qualcuno qualcosa volta ultima ultimo riassumi riassunto dimmi elenca vorrei voglio puoi potresti sapere perche cosa quando dove chi quale quali quanto';

    private static $stop = null;
    private static $qstop = null;

    public static function fold($s)
    {
        $s = function_exists('mb_strtolower') ? mb_strtolower((string)$s, 'UTF-8') : strtolower((string)$s);
        return strtr($s, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n', 'ß' => 'ss', 'œ' => 'oe', 'æ' => 'ae', '’' => "'", '`' => "'",
        ]);
    }

    private static function len($s)
    {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }

    private static function sub($s, $a, $l)
    {
        return function_exists('mb_substr') ? mb_substr($s, $a, $l, 'UTF-8') : substr($s, $a, $l);
    }

    private static function stopSet()
    {
        if (self::$stop === null) self::$stop = array_flip(explode(' ', self::STOP));
        return self::$stop;
    }

    private static function qStopSet()
    {
        if (self::$qstop === null) self::$qstop = array_flip(explode(' ', self::QUERY_STOP));
        return self::$qstop;
    }

    public static function words($text, $dropQueryStop = false)
    {
        $s = self::fold($text);
        if ($s === '' || !preg_match_all('~\d+(?:[.,]\d+)*|\p{L}+~u', $s, $m)) return [];
        $stop = self::stopSet();
        $qstop = $dropQueryStop ? self::qStopSet() : [];
        $out = [];
        foreach ($m[0] as $tok) {
            if (ctype_digit($tok[0])) {
                $norm = str_replace(',', '.', $tok);
                if (strlen($norm) > 20) continue;
                if (strlen($norm) >= 2) $out[] = ['w' => $norm, 'num' => true];
                if (strpos($norm, '.') !== false) {
                    foreach (explode('.', $norm) as $part) {
                        if (strlen($part) >= 2) $out[] = ['w' => $part, 'num' => true];
                    }
                    if (preg_match('~^\d{1,3}(?:\.\d{3})+$~', $norm)) {
                        $out[] = ['w' => str_replace('.', '', $norm), 'num' => true];
                    }
                }
                continue;
            }
            $l = self::len($tok);
            if ($l < 2 || $l > 40) continue;
            if (isset($stop[$tok]) || isset($qstop[$tok])) continue;
            $out[] = ['w' => $tok, 'num' => false];
        }
        return $out;
    }

    public static function stem($w)
    {
        return self::len($w) >= 6 ? '~' . self::sub($w, 0, 5) : null;
    }

    public static function terms($text)
    {
        $set = [];
        foreach (self::words($text) as $x) {
            $set[$x['w']] = true;
            if (!$x['num']) {
                $st = self::stem($x['w']);
                if ($st !== null) $set[$st] = true;
            }
        }
        return array_keys($set);
    }

    public static function queryGroups($text, $dropQueryStop = true)
    {
        $words = self::words($text, $dropQueryStop);
        if (!$words && $dropQueryStop) $words = self::words($text, false);
        $groups = [];
        foreach ($words as $x) {
            if (isset($groups[$x['w']])) continue;
            $groups[$x['w']] = [
                'w' => $x['w'], 'exact' => $x['w'],
                'stem' => $x['num'] ? null : self::stem($x['w']),
                'num' => $x['num'],
            ];
        }
        return array_values($groups);
    }
}

class RecallIndex
{
    const VERSION = 1;
    const SHARDS = 32;
    const REC = 24;

    public static function dir($chatDir) { return $chatDir . '/recall'; }

    public static function varint($n)
    {
        $s = '';
        while ($n >= 128) {
            $s .= chr(($n & 127) | 128);
            $n >>= 7;
        }
        return $s . chr($n);
    }

    public static function readVarint($d, &$o)
    {
        $r = 0; $sh = 0; $len = strlen($d);
        while ($o < $len) {
            $b = ord($d[$o++]);
            $r |= ($b & 127) << $sh;
            if (!($b & 128)) return $r;
            $sh += 7;
            if ($sh > 56) break;
        }
        return null;
    }

    public static function shardOf($term) { return (crc32($term) & 0x7fffffff) % self::SHARDS; }

    public static function shardPath($dir, $s) { return $dir . '/s' . str_pad((string)$s, 2, '0', STR_PAD_LEFT) . '.bin'; }

    public static function readState($dir)
    {
        $f = $dir . '/state.json';
        if (!is_file($f)) return null;
        $j = @file_get_contents($f);
        $a = $j !== false ? json_decode($j, true) : null;
        return is_array($a) ? $a : null;
    }

    public static function writeState($dir, array $st)
    {
        $st['updated'] = time();
        $tmp = $dir . '/.state.' . uniqid('', true) . '.tmp';
        if (@file_put_contents($tmp, json_encode($st, JSON_UNESCAPED_UNICODE), LOCK_EX) === false) return false;
        if (!@rename($tmp, $dir . '/state.json')) { @unlink($tmp); return false; }
        return true;
    }

    public static function rmrf($dir)
    {
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($dir);
    }

    public static function newState()
    {
        return [
            'v' => self::VERSION, 'indexed' => 0, 'first_id' => '', 'last_id' => '',
            'senders' => new stdClass(), 'shard_sizes' => new stdClass(),
            'errors' => 0, 'built_at' => 0, 'stale' => false,
        ];
    }

    public static function prefixValid($chatDir, array $st, $total)
    {
        $n = (int)($st['indexed'] ?? 0);
        if ($n === 0) return true;
        if ($total < $n) return false;
        try {
            $first = readMessagesRange($chatDir, 0, 1);
            $last = readMessagesRange($chatDir, $n - 1, 1);
        } catch (Throwable $e) {
            return false;
        }
        if (empty($first) || empty($last)) return false;
        return substr((string)($first[0]['id'] ?? ''), 0, 16) === (string)($st['first_id'] ?? '')
            && substr((string)($last[0]['id'] ?? ''), 0, 16) === (string)($st['last_id'] ?? '');
    }

    public static function needsWork($st, $total, $reindexAfter)
    {
        if (!$st) return $total > 0;
        if (($st['v'] ?? 0) !== self::VERSION) return true;
        if ((int)($st['indexed'] ?? 0) < $total) return true;
        if (!empty($st['stale'])) return true;
        if ((int)($st['built_at'] ?? 0) < (int)$reindexAfter && $total > 0) return true;
        return false;
    }

    public static function markStale($chatDir)
    {
        $dir = self::dir($chatDir);
        $st = self::readState($dir);
        if ($st && empty($st['stale'])) {
            $st['stale'] = true;
            self::writeState($dir, $st);
        }
    }

    public static function step($chatDir, $deadline, $maxMsgs, $reindexAfter)
    {
        $total = (int)getMessageCount($chatDir);
        $lock = @fopen($chatDir . '/.recall.lock', 'c');
        if (!$lock) return ['status' => 'error', 'indexed' => 0, 'total' => $total, 'error' => 'lock'];
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return ['status' => 'busy', 'indexed' => 0, 'total' => $total];
        }
        try {
            return self::stepLocked($chatDir, $total, $deadline, $maxMsgs, $reindexAfter);
        } catch (Throwable $e) {
            error_log('[recall-index] step failed: ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
            return ['status' => 'error', 'indexed' => 0, 'total' => $total, 'error' => 'exception'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function stepLocked($chatDir, $total, $deadline, $maxMsgs, $reindexAfter)
    {
        $live = self::dir($chatDir);
        $new = $chatDir . '/recall.new';
        $liveSt = self::readState($live);

        if ($liveSt && (int)($liveSt['v'] ?? 0) !== self::VERSION) {
            self::rmrf($live);
            $liveSt = null;
        }

        $work = $live;
        if ($liveSt) {
            $valid = self::prefixValid($chatDir, $liveSt, $total);
            $outdated = !empty($liveSt['stale']) || ((int)($liveSt['built_at'] ?? 0) < (int)$reindexAfter);
            if (!$valid || $outdated) $work = $new;
        }

        if ($work === $new && is_dir($new)) {
            $ns = self::readState($new);
            if (!$ns || (int)($ns['v'] ?? 0) !== self::VERSION || !self::prefixValid($chatDir, $ns, $total)) {
                self::rmrf($new);
            }
        }
        if (!is_dir($work) && !@mkdir($work, 0775, true)) {
            return ['status' => 'error', 'indexed' => 0, 'total' => $total, 'error' => 'mkdir'];
        }

        $st = self::readState($work) ?: self::newState();
        if (!self::recover($work, $st)) {
            self::rmrf($work);
            @mkdir($work, 0775, true);
            $st = self::newState();
        }

        $pos = (int)$st['indexed'];
        $ran = false;
        if ($pos < $total) {
            $ran = true;
            $res = self::indexBatch($chatDir, $work, $st, $total, $deadline, $maxMsgs);
            if ($res !== true) return ['status' => 'error', 'indexed' => $pos, 'total' => $total, 'error' => $res];
        }

        $done = (int)$st['indexed'] >= $total;
        if ($done && ($ran || $work === $new)) {
            $st['built_at'] = time();
            $st['stale'] = false;
            self::writeState($work, $st);
            if ($work === $new) {
                $old = $chatDir . '/recall.old';
                self::rmrf($old);
                if (is_dir($live) && !@rename($live, $old)) {
                    return ['status' => 'error', 'indexed' => (int)$st['indexed'], 'total' => $total, 'error' => 'swap'];
                }
                if (!@rename($new, $live)) {
                    if (is_dir($old)) @rename($old, $live);
                    return ['status' => 'error', 'indexed' => (int)$st['indexed'], 'total' => $total, 'error' => 'swap'];
                }
                self::rmrf($old);
            }
        }
        return ['status' => $done ? 'complete' : 'partial', 'indexed' => (int)$st['indexed'], 'total' => $total];
    }

    private static function recover($dir, array $st)
    {
        clearstatcache(true);
        $sizes = (array)($st['shard_sizes'] ?? []);
        for ($s = 0; $s < self::SHARDS; $s++) {
            $p = self::shardPath($dir, $s);
            $want = (int)($sizes[$s] ?? 0);
            $have = is_file($p) ? (int)filesize($p) : 0;
            if ($have < $want) return false;
            if ($have > $want && !self::truncate($p, $want)) return false;
        }
        $mp = $dir . '/meta.bin';
        $want = (int)$st['indexed'] * self::REC;
        $have = is_file($mp) ? (int)filesize($mp) : 0;
        if ($have < $want) return false;
        if ($have > $want && !self::truncate($mp, $want)) return false;
        return true;
    }

    private static function truncate($path, $size)
    {
        $fh = @fopen($path, 'r+b');
        if (!$fh) return false;
        $ok = ftruncate($fh, $size);
        fclose($fh);
        return $ok;
    }

    private static function indexBatch($chatDir, $work, array &$st, $total, $deadline, $maxMsgs)
    {
        $pos0 = (int)$st['indexed'];
        $idxPath = $chatDir . '/messages.idx';
        $ndPath = $chatDir . '/messages.ndjson';
        $ix = @fopen($idxPath, 'rb');
        $nd = @fopen($ndPath, 'rb');
        if (!$ix || !$nd) { if ($ix) fclose($ix); if ($nd) fclose($nd); return 'files'; }
        fseek($ix, $pos0 * 8);
        $raw = fread($ix, 8);
        fclose($ix);
        if (strlen($raw) !== 8) { fclose($nd); return 'idx'; }
        $u = unpack('J', $raw);
        fseek($nd, (int)$u[1]);

        $senders = (array)$st['senders'];
        $post = [];
        $meta = '';
        $n = 0;
        $firstId = (string)$st['first_id'];
        $lastId = (string)$st['last_id'];
        $errors = (int)$st['errors'];

        while ($n < $maxMsgs && $pos0 + $n < $total) {
            $line = fgets($nd);
            if ($line === false) break;
            $line = rtrim($line, "\r\n");
            $p = $pos0 + $n;
            $id = ''; $ts = 0; $sIdx = 0; $flags = 0;
            $msg = $line !== '' ? json_decode($line, true) : null;
            if (is_array($msg)) {
                $id = substr((string)($msg['id'] ?? ''), 0, 16);
                $t = isset($msg['timestamp']) ? strtotime((string)$msg['timestamp']) : false;
                $ts = ($t !== false && $t > 0 && $t < 4294967295) ? (int)$t : 0;
                $sender = trim((string)($msg['sender'] ?? ''));
                if ($sender !== '') {
                    if (!isset($senders[$sender])) {
                        if (count($senders) < 60000) $senders[$sender] = count($senders) + 1;
                    }
                    $sIdx = (int)($senders[$sender] ?? 0);
                }
                if (!empty($msg['isMine'])) $flags |= 1;
                $deleted = !empty($msg['isDeleted']);
                if ($deleted) $flags |= 2;
                if (!empty($msg['mediaUrl']) || !empty($msg['mediaType'])) $flags |= 4;
                if (!$deleted && isset($msg['text']) && is_string($msg['text']) && $msg['text'] !== '') {
                    foreach (RecallText::terms($msg['text']) as $term) {
                        if (strlen($term) > 120) continue;
                        $post[$term][] = $p;
                    }
                }
            } else {
                $errors++;
            }
            $meta .= str_pad($id, 16, "\0") . pack('N', $ts) . pack('n', $sIdx) . pack('n', $flags);
            if ($p === 0) $firstId = $id;
            $lastId = $id;
            $n++;
            if (($n & 255) === 0 && microtime(true) > $deadline) break;
        }
        fclose($nd);
        if ($n === 0) return 'read';

        $byShard = [];
        foreach ($post as $term => $positions) {
            $prev = 0; $blob = '';
            foreach ($positions as $p) { $blob .= self::varint($p - $prev); $prev = $p; }
            $byShard[self::shardOf($term)][] = chr(strlen($term)) . $term . self::varint(strlen($blob)) . $blob;
        }
        $sizes = (array)$st['shard_sizes'];
        foreach ($byShard as $s => $recs) {
            $buf = implode('', $recs);
            $path = self::shardPath($work, $s);
            if (@file_put_contents($path, $buf, FILE_APPEND | LOCK_EX) !== strlen($buf)) return 'write';
        }
        if (@file_put_contents($work . '/meta.bin', $meta, FILE_APPEND | LOCK_EX) !== strlen($meta)) return 'write';
        clearstatcache(true);
        foreach ($byShard as $s => $_) $sizes[$s] = (int)filesize(self::shardPath($work, $s));

        $st['indexed'] = $pos0 + $n;
        $st['first_id'] = $firstId;
        $st['last_id'] = $lastId;
        $st['senders'] = $senders ?: new stdClass();
        $st['shard_sizes'] = $sizes ?: new stdClass();
        $st['errors'] = $errors;
        if (!self::writeState($work, $st)) return 'state';
        return true;
    }

    public static function lookup($dir, array $terms, $indexed)
    {
        $by = [];
        foreach (array_unique($terms) as $t) $by[self::shardOf($t)][$t] = true;
        $res = [];
        foreach ($by as $s => $want) {
            $p = self::shardPath($dir, $s);
            if (!is_file($p)) continue;
            $d = @file_get_contents($p);
            if ($d === false) continue;
            $len = strlen($d);
            $o = 0;
            while ($o < $len) {
                $tl = ord($d[$o]); $o++;
                $term = substr($d, $o, $tl); $o += $tl;
                $bl = self::readVarint($d, $o);
                if ($bl === null) break;
                if (isset($want[$term])) {
                    $end = $o + $bl; $q = $o; $prev = 0;
                    while ($q < $end) {
                        $delta = self::readVarint($d, $q);
                        if ($delta === null) break;
                        $prev += $delta;
                        if ($prev < $indexed) $res[$term][] = $prev;
                    }
                }
                $o += $bl;
            }
        }
        return $res;
    }

    public static function metaAt($fh, $pos)
    {
        if (fseek($fh, $pos * self::REC) !== 0) return null;
        $r = fread($fh, self::REC);
        if (strlen($r) < self::REC) return null;
        $u = unpack('a16id/Nts/nsender/nflags', $r);
        $u['id'] = rtrim($u['id'], "\0");
        return $u;
    }
}
