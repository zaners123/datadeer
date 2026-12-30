<?php require "/var/www/php/header.php" ?>
<title>Private Chat</title>
<meta http-equiv="refresh" content="15">
<?php require "/var/www/php/bodyTop.php" ?>
<div style="text-align: center">
<h1>
	Private Chat (or go to <a href="/chat">Group chat</a>):

	<br><br>

	Owner's username is "deer"
	<br><br>

	Chat with a user (username case sensitive):
	<form onsubmit="return joinChat()">
		<input name="with" id="user" type="text" placeholder="Username"/>
		<input type="submit" value="Join"/>
	</form>

</h1>

<br>
<?php
require_once "/var/www/php/db.php";
$conn = getPDO("userdata");
$me = $_SESSION["username"];

//echo recent 5 messages

echo "<h1 style='display: inline'>Recent Messages:</h1><br><h2 style='display: inline'><br>";
$sqlres = dbExec($conn,
	'select * from pchat where (msgto = :me1 or msgfrom = :me2) order by msgtime desc limit 5',
	['me1' => $me, 'me2' => $me]
);
while ($r = $sqlres->fetch()) {
	$msg = substr($r["msg"], 0, 32);
	$msg = preg_replace("/\n/"," ",$msg);
	if ($me===$r["msgfrom"]) {
		$name = $r["msgto"];
	} else {
		$name = $r["msgfrom"];
	}
	echo "<a href='chatroom.php?user=".urlencode($name)."'>".htmlspecialchars($r["msgfrom"]).">".htmlspecialchars($r["msgto"])."</a>: ".htmlspecialchars($msg)."<br>";
}




//echo your friends sorted by recency

echo "<br><br></h2><h1 style='display: inline'>Recent Friends:</h1><br><h2 style='display: inline'>";
//if to or from them, sort by time
$sqlres = dbExec($conn,
	'select max(msgtime) as msgtime, msgfrom, msgto from pchat
	 where (msgto = :me1 or msgfrom = :me2) group by msgfrom, msgto order by max(msgtime) desc',
	['me1' => $me, 'me2' => $me]
);
$listed = array();
while ($r = $sqlres->fetch()) {
	if ($r["msgto"]==="") continue;
	//echo implode(",",$r);
	if ($_SESSION["username"]===$r["msgfrom"]) {
		if (isset($listed[$r["msgto"]])) continue;
		$listed[$r["msgto"]]="1";
		$name = $r["msgto"];
	} else {
		if (isset($listed[$r["msgfrom"]])) continue;
		$name = $r["msgfrom"];
		$listed[$r["msgfrom"]]="1";
	}
	echo "<a href='chatroom.php?user=".urlencode($name)."'>".htmlspecialchars($name)."</a><br>";
	//$listed[] = ucfirst($r["msgfrom"]).">".$r["msgto"];
}
echo "</h2>";






//echo json_encode($rows);
?>

<script>
    function joinChat() {
        window.location="chatroom.php?user="+(document.getElementById("user").value);
        return false;
    }
</script>
</div>
<?php require "/var/www/php/footer.php" ?>
