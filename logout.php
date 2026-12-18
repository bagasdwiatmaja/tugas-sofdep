<?php require 'config.php'; if (user()) audit('logout'); session_destroy(); header('Location: login.html');
