<?php

if (!isset($_GET["id"])) return;
$id = urlencode($_GET["id"]);
if (preg_match("/[a-zA-Z]/",$_GET["id"])) {
	//v1 ID
	header("Location: /game/v1/gameView.php?id=".$id);
} else {
	//v2 ID (numeric). Validate before hitting the (integer) id column.
	$gameId = filter_var($_GET["id"], FILTER_VALIDATE_INT);
	if ($gameId === false) exit("Unknown ID");
	require "lib.php";
	$conn = getPDO("userdata");
	$gametype = GameBoard::getGameType($conn, $gameId);
	if (!$gametype || !isset(GameBoard::FOLDERS[$gametype])) exit("Unknown ID");
	header("Location: /game/v2/" . GameBoard::FOLDERS[$gametype] . "/play.php?id=".$gameId);
}
