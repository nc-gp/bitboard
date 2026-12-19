<?php

require_once 'auto_loader.php';

use App\Classes\Response;
use App\Classes\SessionManager;
use Api\Classes\ApiMain;

SessionManager::Start();

Response::SecurityHeaders();
header('Content-Type: application/json');

new ApiMain();

?>