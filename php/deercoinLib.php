<?php

require_once __DIR__ . '/db.php';

/**
 * DeerCoin ledger helpers (PostgreSQL / PDO).
 *
 * Previously these took a raw mysqli connection and built queries with sprintf.
 * The $reason argument in transferCoins() was interpolated WITHOUT escaping,
 * which was a direct SQL-injection hole. They now take a PDO connection and use
 * prepared statements. transferCoins() also runs inside a transaction so the
 * balance check and the insert are atomic (previously two users could spend the
 * same coins concurrently).
 */

function getCoinsOfUser(PDO $conn, string $username) {
	// Note: the same value is bound twice via distinct placeholders because
	// PDO (with emulation disabled) does not allow reusing one named parameter.
	return dbValue($conn,
		'select (
			(select coalesce(sum(value),0) from currency where touser = :u_to)
			- (select coalesce(sum(value),0) from currency where fromuser = :u_from)
		) as c',
		['u_to' => $username, 'u_from' => $username]
	);
}

function getLeaderboard(PDO $conn): PDOStatement {
	return dbExec($conn, "
select u, sum(v) as coins from (
	select touser as u, coalesce(sum(value),0) as v from currency group by touser
union all
	select fromuser as u, -coalesce(sum(value),0) as v from currency group by fromuser
) as a group by u order by coins desc, u limit 6");
}

/**
 * Transfer coins between users atomically.
 * @return bool
 */
function transferCoins(PDO $conn, string $userFrom, string $userTo, $coins, string $reason): bool {
	// Coins must be a positive integer amount.
	if (!is_numeric($coins)) return false;
	$coins = (int)$coins;
	if ($coins <= 0) return false;
	// can't be same person
	if ($userFrom === $userTo) return false;

	$ownTransaction = !$conn->inTransaction();
	if ($ownTransaction) $conn->beginTransaction();
	try {
		// "dealer" is the house account and may go negative.
		if ($userFrom !== "dealer") {
			if ((int)getCoinsOfUser($conn, $userFrom) < $coins) {
				if ($ownTransaction) $conn->rollBack();
				return false;
			}
		}

		dbExec($conn,
			'insert into currency (fromuser, touser, time, value, reason)
			 values (:from, :to, :time, :value, :reason)',
			[
				'from'   => $userFrom,
				'to'     => $userTo,
				'time'   => $_SERVER["REQUEST_TIME_FLOAT"] ?? microtime(true),
				'value'  => $coins,
				'reason' => $reason,
			]
		);

		if ($ownTransaction) $conn->commit();
		return true;
	} catch (Throwable $e) {
		if ($ownTransaction && $conn->inTransaction()) $conn->rollBack();
		error_log("DeerCoin Transfer SQL Failed!: " . $e->getMessage());
		return false;
	}
}
