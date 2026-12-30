<?php require "/var/www/php/header.php" ?>
	<title>About you</title>
<?php require "/var/www/php/bodyTop.php"; ?>
<?php require_once "/var/www/php/config.php"; ?>
<h1>About you:<br>
<?php echo "Your IP: ".htmlspecialchars(clientIP()).":".htmlspecialchars((string)($_SERVER['REMOTE_PORT'] ?? '?'));?><br>
</h1>
<?php require "/var/www/php/footer.php" ?>