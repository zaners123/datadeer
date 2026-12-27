<?php
//main This sends the phone all of the chats the user has yet to read (SQL msgread == 0)
// it is alot more effective than the previous method of sending everything that the app doesn't have (lead to you getting sent things from before you even installed the app)


require "phoneStatus.php";


//what this file does is the phone requests message number 15, so it returns that as a JSON
//you don't need to give it a JSON header because of phoneStatus.php
//header("Content-Type: application/json; charset=UTF-8");

require_once "/var/www/php/db.php";
$conn = getPDO("userdata");
//if the message is (to you AND not read).
$sqlres = dbExec($conn,
	'select msgnum, msgtime, msg, msgfrom from pchat where msgread = 0 and msgto = :me',
	['me' => $_SESSION["username"]]
);
$res = $sqlres->fetchAll();
echo json_encode($res);

//echo '{"time":5,"msg":"Good job signing in. This is MSG'.$_GET["chatNum"].' Hey so how is the family?"}';