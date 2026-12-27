<?php
require_once "/var/www/php/db.php";

/**
 * Add a string's hash to the database
 * @param PDO $conn PDO connection
 * @param string $toAdd string with length < 64
 * @return string the hash
 */
function add($conn, $toAdd) {
    $hash = md5($toAdd);
    // "in"/"out"/"length" are reserved words in Postgres and must be quoted.
    // The md5 is stored as 16 raw bytes (bytea) via decode(...,'hex').
    dbExec($conn,
        'insert into hashes("in","out") values (:in, decode(:hash,\'hex\'))
         on conflict ("in") do nothing',
        ['in' => $toAdd, 'hash' => $hash]
    );
    return $hash;
}

function get($conn, $hash) {
    $sqlres = dbExec($conn,
        'select "in" from hashes where "out" = decode(:hash,\'hex\')',
        ['hash' => $hash]
    );
    return $sqlres->fetchAll();
}

function countAvailableHashes($conn) {
    return dbValue($conn, 'select count(*) as c from hashes');
}

function feed(&$conn, $setToUse, $length, $lengthStart = 0) {
    ob_end_flush();
    for ($curLen=$lengthStart; $curLen<$length; $curLen++) {
        for ($char=0;$char<strlen($setToUse);$char++) {
            $ch = $setToUse[$char];
            // Build all strings of length curLen+1 from the curLen rows by
            // appending one character, hashing with md5, and ignoring dupes.
            $query =
                'insert into hashes("in","out","length")
                 select "in" || :ch1, decode(md5("in" || :ch2),\'hex\'), :newlen
                 from hashes where "length" = :oldlen
                 on conflict ("in") do nothing';
            $params = ['ch1' => $ch, 'ch2' => $ch, 'newlen' => $curLen + 1, 'oldlen' => $curLen];

            $s = time();
            $c = countAvailableHashes($conn);
            $ok = true;
            try {
                dbExec($conn, $query, $params);
            } catch (Throwable $e) {
                $ok = false;
                error_log("md5 feed failed: " . $e->getMessage());
            }
            $c = countAvailableHashes($conn) - $c;
            $s = time() - $s;
            if ($ok) {
                echo "append '" . htmlspecialchars($ch) . "' took $s seconds, added $c rows<br>";
            } else {
                echo "append '" . htmlspecialchars($ch) . "' failed<br>";
            }
        }
    }
}

/**
 * @param string $set something like "abcdefg"
 * @param int $sizeEach something like "2" if you want all 2-letter-pairs
 * @return Generator
 */
function arrayPermutation(string $set, int $sizeEach) {
    $size = strlen($set);
    $y = array_fill(0,$sizeEach,0);
    $yt = implode('',array_fill(0,$sizeEach,$set[0]));
    $x=0;
    while (true) {
        if ($y[$x]<$size) {
            $yt[$x]=$set[$y[$x]++];
            $x=0;
        } else {
            $y[$x]=0;
            $yt[$x]=$set[0];
            $x++;
            if ($x>=$sizeEach) return;
            continue;
        }
        yield $yt;
    }
}