<?php
/** @var App\Core\Router $router  Stateless JSON API for website lead capture. */

use App\Controllers\ApiController;

$router->post('/api/v1/leads', [ApiController::class, 'createLead'], ['nocsrf']);
$router->get('/api/v1/health', [ApiController::class, 'health'], ['nocsrf']);
