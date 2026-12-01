<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\{ApiException, Http};
use App\Controllers\{AuthController, TaskController, AiController};

if ($origin = getenv('CORS_ORIGIN')) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
}

$method = $_SERVER['REQUEST_METHOD'];
$path = '/' . trim(preg_replace('#^/api#', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/'), '/');

$auth = new AuthController();
$tasks = new TaskController();
$ai = new AiController();

$routes = [
    ['POST',   '#^/auth/register$#',  fn() => $auth->register()],
    ['POST',   '#^/auth/login$#',     fn() => $auth->login()],
    ['POST',   '#^/auth/refresh$#',   fn() => $auth->refresh()],
    ['POST',   '#^/auth/logout$#',    fn() => $auth->logout()],
    ['GET',    '#^/auth/me$#',        fn() => $auth->me()],
    ['GET',    '#^/tasks$#',          fn() => $tasks->index()],
    ['POST',   '#^/tasks$#',          fn() => $tasks->store()],
    ['GET',    '#^/tasks/stats$#',    fn() => $tasks->stats()],
    ['GET',    '#^/tasks/(\d+)$#',    fn($id) => $tasks->show((int) $id)],
    ['PUT',    '#^/tasks/(\d+)$#',    fn($id) => $tasks->update((int) $id)],
    ['PATCH',  '#^/tasks/(\d+)$#',    fn($id) => $tasks->update((int) $id)],
    ['DELETE', '#^/tasks/(\d+)$#',    fn($id) => $tasks->destroy((int) $id)],
    ['POST',   '#^/ai/suggest$#',     fn() => $ai->suggest()],
];

try {
    $pathMatched = false;
    foreach ($routes as [$m, $re, $handler]) {
        if (preg_match($re, $path, $mt)) {
            $pathMatched = true;
            if ($m === $method) {
                $handler(...array_slice($mt, 1));
            }
        }
    }
    throw $pathMatched ? new ApiException(405, 'Method not allowed') : new ApiException(404, 'Not found');
} catch (ApiException $e) {
    $body = ['error' => $e->getMessage()];
    if ($e->errors) $body['errors'] = $e->errors;
    Http::json($body, $e->status);
} catch (Throwable $e) {
    error_log((string) $e);
    Http::json(['error' => 'Internal server error'], 500);
}
