<?php
require_once "/var/www/php/db.php";

function addChat($from, $to, $msg) {
	//data = data.split(/[<>]/).join("").split("\\n").join("<br>");
	$msg = preg_replace("/[<>]/","",$msg);
	$msg = preg_replace("/\n/","<br>&emsp;",$msg);
	$conn = getPDO("userdata");
	dbExec($conn,
		'insert into pchat (msgtime, msgfrom, msgto, msg) values (:t, :from, :to, :msg)',
		['t' => time(), 'from' => $from, 'to' => $to, 'msg' => $msg]
	);
}
function readChat($from, $to) {
	$conn = getPDO("userdata");

	//READ - if the message is (to you AND from them) OR (to them AND from you)
	$sqlres = dbExec($conn,
		'select msgtime, msgfrom, msgto, msg from pchat
		 where (msgto = :to1 and msgfrom = :from1) or (msgto = :from2 and msgfrom = :to2)',
		['to1' => $to, 'from1' => $from, 'from2' => $from, 'to2' => $to]
	);

	//WRITE - mark messages (to you AND from them) as read
	dbExec($conn,
		'update pchat set msgread = 1 where msgto = :from and msgfrom = :to',
		['from' => $from, 'to' => $to]
	);

	$rows = array();
	require "/var/www/php/couch.php";
	while ($r = $sqlres->fetch()) {
		$defaultProf = array(
			"username"=>$r["msgfrom"],
			"biography"=>"",
			//a 160x160 PNG, blank by default
			"icon"=>"",
		);

		$userProfile = getDoc("profile",$r["msgfrom"],$defaultProf);

		$row = array();

		if (isset($userProfile["color"])) {
			$row["color"] = $userProfile["color"];
		} else {
			$row["color"] = "#000";
		}
		if (isset($userProfile["icon"])) {
			$row["img"] = $userProfile["icon"];
		} else {
			$row["img"]="";
		}
		$row["name"] = ucfirst($r["msgfrom"]);
		$row["msg"]=$r["msg"];

		//add row/chat to chats sent
		$rows[] = $row;
	}
	return json_encode($rows);
}