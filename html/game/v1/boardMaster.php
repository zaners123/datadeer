<?php

require_once "/var/www/php/db.php";

function ended($id) {
	require_once "/var/www/php/couch.php";
	$doc = getDocUnsafe("gamematch","games");
	$doc[loadBoard($id)[0]]="x";
	setDoc("gamematch","games",$doc);
}
function saveBoard($id, $board) {
    //the board array should hold:
    //who's turn it is
    //one byte per spot on the grid
    $boardJSON = json_encode($board);
	$conn = getPDO("userdata");
    dbExec($conn,
        'insert into chess (id, grid) values (:id, :grid)
         on conflict (id) do update set grid = excluded.grid',
        ['id' => $id, 'grid' => $boardJSON]
    );
}
function loadBoard($id) {
	$conn = getPDO("userdata");
    $grid = dbValue($conn, 'select grid from chess where id = :id', ['id' => $id]);
    return $grid === null ? "nobadid" : $grid;
}