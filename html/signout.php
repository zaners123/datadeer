<?php

//log file
require "/var/www/php/lib.php";
securityLog("User Signing Out");

//sign out
require "/var/www/php/startSession.php";
$_SESSION = array();
session_destroy();

//delete "Remember Me" cookies (or else it keeps signing them in...)
//Must use the same path the cookies were set with ('/') for the delete to take.
setcookie("rememberuser","",["expires"=>time()-3600,"path"=>"/"]);
setcookie("rememberkey","",["expires"=>time()-3600,"path"=>"/"]);

//redirect to sign in page to show they are signed out.
header("Location: /");