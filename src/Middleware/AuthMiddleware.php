<?php
declare(strict_types=1);
namespace Hive\POS\Middleware;
use Hive\POS\Config\Database;
use Hive\POS\Config\App;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;

class AuthMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Handler $handler): Response
    {
        $authHeader = $request->getHeaderLine('Authorization');
        if (!preg_match('/Bearer\s+(.+)/', $authHeader, $matches)) {
            $response = new \Slim\Psr7\Response(401);
            $response->getBody()->write(json_encode(['error'=>'Missing token']));
            return $response->withHeader('Content-Type','application/json');
        }
        try {
            $decoded = JWT::decode($matches[1], new Key(App::getJwtSecret(), 'HS256'));
            $user = Database::fetch('SELECT id, email, display_name, role, company_id FROM "user" WHERE id = :id AND is_active = true', ['id'=>$decoded->sub]);
            if (!$user) throw new \Exception('User not found');
            $request = $request->withAttribute('user', $user)->withAttribute('user_id', $user['id'])->withAttribute('company_id', $user['company_id']);
        } catch (ExpiredException $e) {
            $response = new \Slim\Psr7\Response(401);
            $response->getBody()->write(json_encode(['error'=>'Token expired']));
            return $response->withHeader('Content-Type','application/json');
        } catch (\Exception $e) {
            $response = new \Slim\Psr7\Response(401);
            $response->getBody()->write(json_encode(['error'=>'Invalid token']));
            return $response->withHeader('Content-Type','application/json');
        }
        return $handler->handle($request);
    }
}
