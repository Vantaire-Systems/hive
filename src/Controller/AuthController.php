<?php
declare(strict_types=1);

namespace Hive\POS\Controller;

use Hive\POS\Config\App;
use Hive\POS\Config\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class AuthController
{
    public function login(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $email = $body['email'] ?? '';
        $password = $body['password'] ?? '';

        if (!$email || !$password) {
            return $this->json($response, ['error' => 'Email and password required'], 400);
        }

        $user = Database::fetch(
            'SELECT u.id, u.email, u.password_hash, u.display_name, u.role, u.company_id, u.is_active, c.name as company_name
             FROM "user" u JOIN company c ON c.id = u.company_id
             WHERE u.email = :email AND u.is_active = true',
            ['email' => $email]
        );

        if (!$user || !password_verify($password, $user['password_hash'])) {
            return $this->json($response, ['error' => 'Invalid credentials'], 401);
        }

        $token = $this->generateToken($user);

        return $this->json($response, [
            'token' => $token,
            'user' => [
                'id' => $user['id'],
                'email' => $user['email'],
                'display_name' => $user['display_name'],
                'role' => $user['role'],
                'company_id' => $user['company_id'],
                'company_name' => $user['company_name'],
            ]
        ]);
    }

    private function generateToken(array $user): string
    {
        $payload = [
            'iss' => 'hive',
            'iat' => time(),
            'exp' => time() + (86400 * 7), // 7 days
            'sub' => $user['id'],
            'company_id' => $user['company_id'],
            'role' => $user['role'],
        ];
        return JWT::encode($payload, App::getJwtSecret(), 'HS256');
    }

    public function me(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        return $this->json($response, ['user' => $user]);
    }

    private function json(Response $response, $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
