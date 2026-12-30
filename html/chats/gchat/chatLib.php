<?php

require_once "/var/www/php/db.php";

function addChat($room,$username,$chat) {
	$conn = getPDO("userdata");

//                        data = data.split(/[<>]/).join("").split("\\n").join("<br>");
	$chat = preg_replace("/[<>]/","",$chat);
	$chat = preg_replace("/\n/","<br>&emsp;",$chat);

	if ($room == "anonymous") $username = "anon";

	dbExec($conn,
		'insert into chat (username, room, text) values (:u, :room, :text)',
		['u' => $username, 'room' => $room, 'text' => $chat]
	);
}
/**Takes the text of that chatroom and reads it*/
function readChat($room) {
	if ($room == "suggest") return "PRIVATE";
	$conn = getPDO("userdata");
	$sqlres = dbExec($conn,
		'select username, text from chat where room = :room',
		['room' => $room]
	);

	$rows = array();
	require_once "/var/www/php/couch.php";
	while ($r = $sqlres->fetch()) {
		//echo implode(",",$r);


		//image icon
		$prof = array(
			"username"=>$r["username"],
			"biography"=>"",
			//a 160x160 PNG, blank by default
			"icon"=>"",
		);
		$userProfile = getDoc("profile",strtolower($r["username"]),$prof);

		//row is the message in chat, with text, color, image, etc
		$row = array();


		if (isset($userProfile["icon"])) {
			$row["img"] = $userProfile["icon"];
		}


		if (isset($userProfile["color"])) {
			$row["color"] = $userProfile["color"];
		} else {
			$row["color"] = "#000";
		}
		$row["name"] = ucfirst($r["username"]);
		$row["msg"]=$r["text"];

		//add row/chat to chats sent
		$rows[] = $row;
	}
	return json_encode($rows);
}