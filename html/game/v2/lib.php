<?php

require_once "/var/www/php/db.php";

//main creates standardized gameboard format, where
// NOTE: the column named "user" is a reserved word in PostgreSQL and MUST be
// quoted as "user" in every query below.

abstract class GameBoard {
	protected $id;
	protected $time_start;
	protected $time_end;
	protected $board;


	protected $gametype;
	const CHESS = 0;
	const CHECKERS = 1;
	const BATTLESHIP = 2;
	const MINESWEEPER = 3;
	const SUDOKU = 4;
	const TICTACTOE = 5;
	const CONNECT = 6;
	const POKER = 7;
	const FOLDERS = [
		3 => "minesweeper",
		4 => "sudoku",
		5 => "tictactoe",
		7 => "poker",
	];
	protected $size;
	//the current player's role
	protected $role;

	//main sql variables
	public function getID() {
		return $this->id;
	}

	public function __construct() {
	}

	public static function getGameType($conn, $id) {
		return dbValue($conn,
			"select gametype as g from game where id = :id",
			['id' => $id]
		);
	}

	public static function isInGame($conn, $id, $user) {
		return dbValue($conn,
			'select "user" as u from game join game_turn using (id)
			 where id = :id and "user" = :u',
			['id' => $id, 'u' => $user]
		) !== null;
	}

	protected static function getPlayerList($conn, $id) {
		$res = dbExec($conn,
			'select "user" as c from game join game_turn using (id)
			 where id = :id order by turn',
			['id' => $id]
		);
		$ret = [];
		while ($row = $res->fetch()) {
			//ret row, shaggy
			$ret[] = $row["c"];
		}
		return $ret;
	}

	protected static function getNumPlayers($conn, $id) {
		return dbValue($conn,
			"select count(*) as c from game join game_turn using (id) where id = :id",
			['id' => $id]
		);
	}

	public static function letPlayerJoinGame($conn, $id, $role, $players) {
		//add player's role and name to the board slot, if necessary
		dbExec($conn,
			'insert into game_turn(id, "user", role, turn) values (:id, :u, :role, :turn)',
			[
				'id'   => $id,
				'u'    => $_SESSION["username"],
				'role' => $role,
				'turn' => $players,
			]
		);
		return true;
	}

	/**
	 * When overriding, follow the general structure of GameBoard::playerWantsToJoinGame function
	 * @param $players int number of players
	 * @return bool|string Returns role if player can join, or false if they can't
	 */
	public function canPlayerJoinGame($conn, $players) {
		//add them to the game
		if ($players >= 1) return false;
		return "singleplayer";
	}

	/**
	 * Fills variable with data from SQL at ID=$id and user=$_SESSION["username"]
	 * @param $id int ID from SQL table
	 */
	public function populateFromID($id) {
		//This function could also be called "Join Game"
		$conn = getPDO("userdata");

		$isInGame = self::isInGame($conn, $id, $_SESSION["username"]);
		if (!$isInGame) {
			$players = $this->getNumPlayers($conn, $id);
			$role = $this->canPlayerJoinGame($conn, $players);
//			error_log("ROLE == ".$role);
			if ($role) {
				self::letPlayerJoinGame($conn, $id, $role, $players);
			} else {
				exit("GAME FULL");
			}
		}

		//find the board
		$result = dbRow($conn,
			'select time_start, time_end, board, gametype, size, role
			 from game join game_turn using (id)
			 where id = :id and "user" = :u',
			['id' => $id, 'u' => $_SESSION["username"]]
		);
		$this->time_start = $result["time_start"];
		$this->time_end = $result["time_end"];
		$this->board = json_decode($result["board"], true);
		$this->gametype = $result["gametype"];
		$this->size = $result["size"];
		$this->role = $result["role"];
		$this->id = $id;
	}

	/**
	 * Generates new board. Do this by first validating the size, then setting the size, then setting everything else
	 * make sure to call parent. SET SIZE AT START so you can use parseSize in the generate function (necessary because that's the only real use of the size function)
	 */
	public abstract function populateByGenerate($size);
	//		$this->size = $size;
	//		$this->sqlInsertBoard();
	//main user input/output
	/**
	 * An ajax call will pass JSON input data to request.php, which will be fed directly here. PROCESS USER INPUT
	 * main remember to call $this->sqlUpdateBoard();
	 * main uses $_GET to pass input
	 */
	public abstract function takeInput();

	/**
	 *    Given to user so they can choose updateBoard()
	 */
	public abstract function getSanitizedBoard();

	const LOST = -1;
	const ACTIVE = 0;

	/**
	 * Should be conditionally called in takeInput, if they won
	 */
	public function setGameToWon() {
		if (!$this->time_end) {
			$this->time_end = $_SERVER["REQUEST_TIME_FLOAT"];
		}
	}

	public function setGameToLost() {
		$this->time_end = -1;
	}

	public function isWon() {
		return (!$this->isLost() && !$this->isActive());
	}

	public function isLost() {
		return $this->time_end == self::LOST;
	}

	public function isActive() {
		return $this->time_end == self::ACTIVE;
	}

	//main sql storage

	protected static function getActivePlayer($conn, $id) {
		return self::getPlayerByTurnNumber($conn, $id, 0);
	}

	protected static function getPlayerByTurnNumber($conn, $id, $turn) {
		$turn = $turn % self::getNumPlayers($conn, $id);
		return dbValue($conn,
			'select "user" from game_turn where id = :id and turn = :turn',
			['id' => $id, 'turn' => $turn]
		);
	}

	public static function getPlayerTurnNumber($conn, $id, $user) {
		return dbValue($conn,
			'select turn from game_turn where id = :id and "user" = :u',
			['id' => $id, 'u' => $user]
		);
	}

	protected static function kickPlayer($conn, $id, $user) {
		echo "KICKED";
		dbExec($conn,
			'delete from game_turn where id = :id and "user" = :u',
			['id' => $id, 'u' => $user]
		);
	}

	protected function toggleTurn($conn) {
		//main cycle turn
		$players = $this->getNumPlayers($conn, $this->id);
		dbExec($conn,
			'update game_turn set turn = mod(turn + 1, cast(:players as int)) where id = :id',
			['players' => $players, 'id' => $this->id]
		);
	}

	/**
	 * Takes board data and inserts it into minesweeper table. Also assigns board an ID (because of autoincrement).
	 */
	public function sqlInsertBoard() {
		$conn = getPDO("userdata");
		$this->id = dbValue($conn,
			"insert into game(time_start, board, gametype, size)
			 values (:ts, :board, :gametype, :size) returning id",
			[
				'ts'       => $_SERVER["REQUEST_TIME_FLOAT"],
				'board'    => json_encode($this->board),
				'gametype' => $this->gametype,
				'size'     => $this->size,
			]
		);
		return $this->id;
	}

	/**
	 * Runs a SQL update off of given board data
	 */
	public function sqlUpdateBoard() {
		$conn = getPDO("userdata");
		if (!$this->time_end) $this->time_end = 0;
		dbExec($conn,
			"update game set time_end = :te, board = :board where id = :id",
			[
				'te'    => $this->time_end,
				'board' => json_encode($this->board),
				'id'    => $this->id,
			]
		);
	}
}