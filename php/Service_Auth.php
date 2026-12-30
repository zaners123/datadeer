<?php

require_once __DIR__ . '/db.php';

/**
 * Authentication / session service.
 *
 * Rewritten to use PDO prepared statements against PostgreSQL. Previously every
 * query was assembled with sprintf()+mysqli_real_escape_string(), which is
 * fragile and was the root of the site's SQL-injection risk. All user input is
 * now bound as parameters.
 *
 * Security hardening in this file:
 *  - Prepared statements everywhere (no string-built SQL).
 *  - "Remember me" tokens are stored *hashed* (SHA-256) so a database leak does
 *    not hand an attacker working login cookies.
 *  - Token comparison uses hash_equals() (constant time).
 *  - Remember cookies are HttpOnly + Secure (when on HTTPS) + SameSite=Lax.
 *  - Session ID is regenerated on login to prevent session fixation.
 */
class Service_Auth {

	private $db = null;

	private static $sing = null;

	function __construct() {
	}

	/**
	 * Alias for getSingleton
	 * @return Service_Auth
	 */
	static function sing() {
		return self::getSingleton();
	}

	/**
	 * @return Service_Auth
	 */
	static function getSingleton() {
		if (self::$sing != null) return self::$sing;
		return self::$sing = new Service_Auth();
	}

	/**
	 * Returns the shared PDO connection with the given schema selected.
	 * @param string $database Legacy database name (mapped to a Postgres schema)
	 * @return PDO
	 */
	function getDB(string $database = 'userdata'): PDO {
		return $this->db = getPDO($database);
	}

	/** Hash a remember-me token before it touches the database. */
	private static function hashToken(string $token): string {
		return hash('sha256', $token);
	}

	/** Set a cookie with safe defaults (HttpOnly, Secure on HTTPS, SameSite). */
	private static function setSecureCookie(string $name, string $value, int $expire): void {
		$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
			|| (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
		setcookie($name, $value, [
			'expires'  => $expire,
			'path'     => '/',
			'secure'   => $https,
			'httponly' => true,
			'samesite' => 'Lax',
		]);
	}

	/**
	 * Returns the username if the (user, key) remember pair is valid, else null.
	 * @param string $user string rememberuser cookie
	 * @param string $key  string rememberkey cookie
	 * @return string|null
	 */
	function isRemembered(string $user, string $key) {
		$user = self::filterUsername($user);
		if ($user === null || $key === '') return null;
		$conn = $this->getDB('userdata');
		$stored = dbValue($conn,
			'select rememberkey from remember where rememberuser = ?',
			[$user]
		);
		if ($stored !== null && hash_equals((string)$stored, self::hashToken($key))) {
			return $user;
		}
		return null;
	}

	/**
	 * Tries remembering user with cookies and signing them in
	 */
	function tryRememberingUser() {
		if (!array_key_exists("rememberuser", $_COOKIE) || !array_key_exists("rememberkey", $_COOKIE)) return;
		$user = $_COOKIE["rememberuser"];
		$key = $_COOKIE["rememberkey"];
		if ($this->getUser() != null) return;
		$user = $this->isRemembered($user, $key);
		if ($user) {
			$this->setUser($user);
		}
	}

	/**Filters username to an allowed username. Returns valid username, or null on error
	 * @param string $user
	 * @return string|null
	 */
	static function filterUsername($user) {
		if ($user == null || is_array($user)) return null;
		$user = preg_replace("/[\W]/", "", strtolower($user));
		if (preg_match('/[\W]/', $user)) return null;
		if (strlen($user) < 4 || strlen($user) > 30) return null;
		return $user;
	}

	/**Filters password to an allowed password. Returns valid password, or null on error
	 * @param string $password
	 * @return string|null
	 */
	private static function filterPassword($password) {
		if ($password == null || is_array($password)) return null;
		if (strlen($password) < 4 || strlen($password) > 7000) return null;
		return $password;
	}

	static function setUser($user) {
		if ($user == null) return;
		$_SESSION["username"] = self::filterUsername($user);
	}

	static function getUser() {
		if (isset($_SESSION) && array_key_exists("username", $_SESSION)) {
			return $_SESSION["username"];
		} else {
			return null;
		}
	}

	function setRememberMeKey($username) {
		$username = self::filterUsername($username);
		if ($username === null) return false;
		$conn = $this->getDB('userdata');

		$existingHash = dbValue($conn,
			'select rememberkey from remember where rememberuser = ?',
			[$username]
		);

		if ($existingHash === null) {
			// generate a cryptographically random token for the client cookie
			$keyspace = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
			$keyspacelen = strlen($keyspace);
			$rememberlength = 64;
			$rememberkey = "";
			try {
				for ($i = 0; $i < $rememberlength; ++$i) {
					$rememberkey .= $keyspace[random_int(0, $keyspacelen - 1)];
				}
			} catch (Exception $e) {
				error_log("NO ENTROPY FOR REMEMBER COOKIE");
				return false;
			}
			// Store only the HASH of the token server-side.
			dbExec($conn,
				'insert into remember (rememberuser, rememberkey) values (?, ?)
				 on conflict (rememberuser) do update set rememberkey = excluded.rememberkey',
				[$username, self::hashToken($rememberkey)]
			);
		} else {
			// A token already exists but we only kept its hash, so we cannot
			// recover the plaintext. Issue a fresh token instead.
			$keyspace = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
			$keyspacelen = strlen($keyspace);
			$rememberkey = "";
			try {
				for ($i = 0; $i < 64; ++$i) {
					$rememberkey .= $keyspace[random_int(0, $keyspacelen - 1)];
				}
			} catch (Exception $e) {
				error_log("NO ENTROPY FOR REMEMBER COOKIE");
				return false;
			}
			dbExec($conn,
				'update remember set rememberkey = ? where rememberuser = ?',
				[self::hashToken($rememberkey), $username]
			);
		}

		$expire = time() + 60 * 60 * 24 * 365 * 10; // about 10 years
		self::setSecureCookie("rememberuser", $username, $expire);
		self::setSecureCookie("rememberkey", $rememberkey, $expire);
		return true;
	}

	/**
	 * @param string $username
	 * @return bool - iff username exists
	 */
	function userExists(string $username) {
		$username = self::filterUsername($username);
		if ($username == null) return false;
		$conn = $this->getDB('userdata');
		return dbValue($conn,
			'select username from accounts where username = ?',
			[$username]
		) !== null;
	}

	/**
	 * Makes a new user account
	 * @param string $username
	 * @param string $password
	 * @return bool
	 */
	function createAccount(string $username, string $password) {
		$username = self::filterUsername($username);
		$password = self::filterPassword($password);
		if ($username == null || $password == null) return false;
		if ($this->userExists($username)) return false;
		$conn = $this->getDB('userdata');
		dbExec($conn,
			'insert into accounts (username, passwordslow) values (?, ?)',
			[$username, password_hash($password, PASSWORD_DEFAULT)]
		);
		return true;
	}

	/**The old (still supported for users that haven't signed in in over a year) authentication method
	 * @param string $username
	 * @param string $password
	 * @param bool $remember
	 * @return bool
	 */
	private function authenticateOld(string $username, string $password, bool $remember) {
		$conn = $this->getDB('userdata');
		$match = dbValue($conn,
			'select username from accounts where username = ? and password = ?',
			[$username, hash("sha512", $password)]
		);
		if ($match === null) {
			securityLog("Failed old login, too");
			return false;
		}
		securityLog("Succeeded SHA512 login; upgrading to password_verify hash");
		dbExec($conn,
			'update accounts set password = NULL, passwordslow = ? where username = ?',
			[password_hash($password, PASSWORD_DEFAULT), $username]
		);
		return true;
	}

	/**Sees if user can authenticate. Returns yes if they can.
	 * @param string $username
	 * @param string $password
	 * @param bool $remember
	 * @return bool
	 */
	function canAuthenticate(string $username, string $password, bool $remember) {
		$username = self::filterUsername($username);
		$password = self::filterPassword($password);
		if ($username == null || $password == null) return false;
		$conn = $this->getDB('userdata');
		$row = dbRow($conn,
			'select passwordslow from accounts where username = ?',
			[$username]
		);
		if ($row === null) return false;
		if (!empty($row["passwordslow"]) && password_verify($password, $row["passwordslow"])) {
			securityLog("Successful sign in using secure method");
			return true;
		}
		securityLog("Failed new Login, trying old login");
		return $this->authenticateOld($username, $password, $remember);
	}

	/**
	 * Attempts to authenticate this user. If successful, this signs them in (if you just wanna see if they're legit, use canAuthenticate
	 * This is called when the user signs in OR makes an account
	 * @param string $username user's plaintext username
	 * @param string $password user's plaintext password
	 * @param bool $remember if you wanna set a "remember me" cookie
	 * @return bool true on success
	 */
	function authenticate(string $username, string $password, bool $remember) {
		if ($this->canAuthenticate($username, $password, $remember)) {
			$this->authorize($username, $remember);
			return true;
		} else {
			return false;
		}
	}

	/**
	 * Signs the user in and might set the the "remember me" key
	 * @param string $username their username
	 * @param bool $remember if you wanna give them a "remember me" cookie
	 * @return boolean true if it could make a remember cookie
	 */
	function authorize(string $username, bool $remember) {
		// Regenerate the session ID on privilege change to block session fixation.
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_regenerate_id(true);
		}
		//double check its lowercase
		self::setUser($username);
		if ($remember) {
			return $this->setRememberMeKey($username);
		}
		securityLog("Successful sign in");
		return true;
	}
}
