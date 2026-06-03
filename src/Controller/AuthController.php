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
    // ── EMAIL/PASSWORD LOGIN ──
    public function login(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $email = trim($body['email'] ?? '');
        $password = $body['password'] ?? '';

        if (!$email || !$password) {
            return $this->json($response, ['error' => 'Email and password required'], 400);
        }

        $user = Database::fetch(
            'SELECT u.id, u.email, u.password_hash, u.display_name, u.role, u.company_id, u.is_active, c.name as company_name, c.license_number
             FROM "user" u JOIN company c ON c.id = u.company_id
             WHERE u.email = :email AND u.is_active = true',
            ['email' => strtolower($email)]
        );

        if (!$user || !password_verify($password, $user['password_hash'])) {
            return $this->json($response, ['error' => 'Invalid email or password'], 401);
        }

        // Update last login
        Database::query('UPDATE "user" SET last_login_at = NOW() WHERE id = :id', ['id' => $user['id']]);

        $token = $this->generateToken($user);

        return $this->json($response, [
            'token' => $token,
            'user' => $this->sanitizeUser($user),
        ]);
    }

    // ── GOOGLE OAUTH LOGIN ──
    public function googleLogin(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $credential = $body['credential'] ?? ''; // Google JWT credential

        if (!$credential) {
            return $this->json($response, ['error' => 'Google credential required'], 400);
        }

        // Verify Google JWT (simplified — in production verify with Google's certs)
        $parts = explode('.', $credential);
        if (count($parts) !== 3) {
            return $this->json($response, ['error' => 'Invalid Google credential'], 400);
        }

        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        if (!$payload || !isset($payload['email'])) {
            return $this->json($response, ['error' => 'Invalid Google payload'], 400);
        }

        $email = strtolower($payload['email']);
        $name = $payload['name'] ?? $payload['given_name'] ?? 'User';
        $picture = $payload['picture'] ?? null;

        // Check if user exists
        $user = Database::fetch(
            'SELECT u.id, u.email, u.display_name, u.role, u.company_id, u.is_active, c.name as company_name, c.license_number
             FROM "user" u JOIN company c ON c.id = u.company_id
             WHERE u.email = :email AND u.is_active = true',
            ['email' => $email]
        );

        if (!$user) {
            // Check for pending invitation
            $invite = Database::fetch(
                'SELECT i.*, c.name as company_name FROM user_invitation i
                 JOIN company c ON c.id = i.company_id
                 WHERE i.email = :email AND i.status = \'pending\' AND i.expires_at > NOW()',
                ['email' => $email]
            );

            if ($invite) {
                // Auto-create user from invitation
                $userId = Database::insert('"user"', [
                    'company_id' => $invite['company_id'],
                    'email' => $email,
                    'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT), // Random password (use Google)
                    'display_name' => $name,
                    'role' => $invite['role'],
                    'auth_provider' => 'google',
                    'is_active' => true,
                ]);
                Database::query('UPDATE user_invitation SET status = \'accepted\', accepted_at = NOW() WHERE id = :id', ['id' => $invite['id']]);

                $user = Database::fetch(
                    'SELECT u.id, u.email, u.display_name, u.role, u.company_id, u.is_active, c.name as company_name, c.license_number
                     FROM "user" u JOIN company c ON c.id = u.company_id
                     WHERE u.id = :id',
                    ['id' => $userId]
                );
            } else {
                return $this->json($response, [
                    'error' => 'No account found. Ask your store owner to invite you.',
                    'needsInvite' => true,
                    'email' => $email,
                ], 404);
            }
        }

        if (!$user['is_active']) {
            return $this->json($response, ['error' => 'Account is deactivated. Contact your store owner.'], 403);
        }

        // Update display name and last login
        Database::query('UPDATE "user" SET display_name = :name, last_login_at = NOW() WHERE id = :id', ['name' => $name, 'id' => $user['id']]);

        $token = $this->generateToken($user);

        return $this->json($response, [
            'token' => $token,
            'user' => $this->sanitizeUser($user),
            'authProvider' => 'google',
        ]);
    }

    // ── REGISTER NEW STORE ──
    public function register(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $email = trim($body['email'] ?? '');
        $password = $body['password'] ?? '';
        $displayName = trim($body['display_name'] ?? '');
        $companyName = trim($body['company_name'] ?? '');
        $licenseNumber = trim($body['license_number'] ?? '');
        $tier = $body['tier'] ?? 'seed';
        $city = trim($body['city'] ?? '');
        $state = trim($body['state'] ?? 'OK');

        // Validation
        if (!$email || !$password || !$displayName || !$companyName) {
            return $this->json($response, ['error' => 'Email, password, name, and store name are required'], 400);
        }
        if (strlen($password) < 8) {
            return $this->json($response, ['error' => 'Password must be at least 8 characters'], 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json($response, ['error' => 'Invalid email address'], 400);
        }
        if (!in_array($tier, ['seed', 'grove', 'hive'])) {
            $tier = 'seed';
        }

        // Check if email already exists
        $existing = Database::fetch('SELECT id FROM "user" WHERE email = :email', ['email' => strtolower($email)]);
        if ($existing) {
            return $this->json($response, ['error' => 'An account with this email already exists'], 409);
        }

        $db = Database::getConnection();
        try {
            $db->beginTransaction();

            // Create company
            $companyId = Database::insert('company', [
                'name' => $companyName,
                'license_number' => $licenseNumber ?: 'PENDING-' . strtoupper(substr(md5(uniqid()), 0, 8)),
                'tier' => $tier,
                'city' => $city,
                'state' => $state,
                'is_active' => true,
            ]);

            // Create owner user
            $userId = Database::insert('user', [
                'company_id' => $companyId,
                'email' => strtolower($email),
                'password_hash' => password_hash($password, PASSWORD_BCRYPT),
                'display_name' => $displayName,
                'role' => 'owner',
                'auth_provider' => 'email',
                'is_active' => true,
                'last_login_at' => date('c'),
            ]);

            $db->commit();

            $user = Database::fetch(
                'SELECT u.id, u.email, u.display_name, u.role, u.company_id, u.is_active, c.name as company_name, c.license_number
                 FROM "user" u JOIN company c ON c.id = u.company_id
                 WHERE u.id = :id',
                ['id' => $userId]
            );

            $token = $this->generateToken($user);

            return $this->json($response, [
                'token' => $token,
                'user' => $this->sanitizeUser($user),
                'message' => 'Store created successfully! You are the owner.',
            ], 201);
        } catch (\Exception $e) {
            $db->rollBack();
            return $this->json($response, ['error' => 'Registration failed: ' . $e->getMessage()], 500);
        }
    }

    // ── INVITE STAFF MEMBER ──
    public function invite(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $uid = $request->getAttribute('user_id');
        $body = $request->getParsedBody();
        $email = trim($body['email'] ?? '');
        $role = $body['role'] ?? 'staff';

        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->json($response, ['error' => 'Valid email required'], 400);
        }
        if (!in_array($role, ['manager', 'staff'])) {
            $role = 'staff';
        }

        // Check if user already exists
        $existing = Database::fetch('SELECT id FROM "user" WHERE email = :email', ['email' => strtolower($email)]);
        if ($existing) {
            return $this->json($response, ['error' => 'User with this email already exists'], 409);
        }

        // Check for existing pending invitation
        $existingInvite = Database::fetch(
            'SELECT id FROM user_invitation WHERE email = :email AND company_id = :cid AND status = \'pending\'',
            ['email' => strtolower($email), 'cid' => $cid]
        );
        if ($existingInvite) {
            return $this->json($response, ['error' => 'Invitation already sent to this email'], 409);
        }

        // Create invitation
        $inviteId = Database::insert('user_invitation', [
            'company_id' => $cid,
            'email' => strtolower($email),
            'role' => $role,
            'invited_by' => $uid,
            'status' => 'pending',
            'token' => bin2hex(random_bytes(32)),
            'expires_at' => date('c', strtotime('+7 days')),
        ]);

        // TODO: Send email with invitation link
        // For now, return the token in the response
        return $this->json($response, [
            'message' => 'Invitation sent',
            'invite_token' => Database::fetch('SELECT token FROM user_invitation WHERE id = :id', ['id' => $inviteId])['token'],
        ]);
    }

    // ── CURRENT USER ──
    public function me(Request $request, Response $response): Response
    {
        $user = $request->getAttribute('user');
        return $this->json($response, ['user' => $this->sanitizeUser($user)]);
    }

    // ── HELPERS ──
    private function generateToken(array $user): string
    {
        $payload = [
            'iss' => 'hive-pos',
            'iat' => time(),
            'exp' => time() + (86400 * 30), // 30 days
            'sub' => $user['id'],
            'company_id' => $user['company_id'],
            'role' => $user['role'],
        ];
        return JWT::encode($payload, App::getJwtSecret(), 'HS256');
    }

    private function sanitizeUser(array $user): array
    {
        return [
            'id' => $user['id'],
            'email' => $user['email'],
            'display_name' => $user['display_name'],
            'role' => $user['role'],
            'company_id' => $user['company_id'],
            'company_name' => $user['company_name'] ?? null,
            'license_number' => $user['license_number'] ?? null,
        ];
    }

    private function json(Response $r, $d, int $s = 200): Response
    {
        $r->getBody()->write(json_encode($d));
        return $r->withHeader('Content-Type', 'application/json')->withStatus($s);
    }
}
