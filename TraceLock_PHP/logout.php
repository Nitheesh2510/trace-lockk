<?php require __DIR__.'/lib/auth.php';start_auth();if($_SERVER['REQUEST_METHOD']==='POST'&&csrf_ok((string)($_POST['csrf']??''))){$_SESSION=[];session_destroy();}header('Location: index.php');
