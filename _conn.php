<?php

$servername = "srv1235.hstgr.io";
$username = "u489314373_sump";
$password = "sumpyDumpy!7";
$dbname = "u489314373_tansiocodb";
$port = 3306;

$conn = new mysqli($servername, $username, $password, $dbname, $port);

if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

?> 