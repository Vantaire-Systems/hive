<?php
declare(strict_types=1);
namespace Hive\POS\Controller;
use Hive\POS\Config\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class ContactController
{
    public function list(Request $request, Response $response): Response
    {
        $cid = $request->getAttribute('company_id');
        $search = $request->getQueryParams()['search'] ?? '';
        if ($search) {
            $contacts = Database::fetchAll(
                "SELECT * FROM contact WHERE company_id = :cid AND is_active = true
                 AND (first_name ILIKE :s OR last_name ILIKE :s OR omma_card_number ILIKE :s OR phone ILIKE :s)
                 ORDER BY last_name, first_name LIMIT 50",
                ['cid' => $cid, 's' => "%$search%"]
            );
        } else {
            $contacts = Database::fetchAll(
                "SELECT * FROM contact WHERE company_id = :cid AND is_active = true ORDER BY last_name, first_name LIMIT 100",
                ['cid' => $cid]
            );
        }
        return $this->json($response, ['contacts' => $contacts]);
    }

    public function get(Request $request, Response $response, array $args): Response
    {
        $c = Database::fetch("SELECT * FROM contact WHERE id = :id AND company_id = :cid", ['id'=>$args['id'], 'cid'=>$request->getAttribute('company_id')]);
        if (!$c) return $this->json($response, ['error'=>'Not found'], 404);
        return $this->json($response, ['contact'=>$c]);
    }

    public function create(Request $request, Response $response): Response
    {
        $b = $request->getParsedBody();
        $data = [
            'company_id' => $request->getAttribute('company_id'),
            'first_name' => $b['first_name']??'', 'last_name' => $b['last_name']??'',
            'email' => $b['email']??null, 'phone' => $b['phone']??null,
            'date_of_birth' => $b['date_of_birth']??'', 'omma_card_number' => $b['omma_card_number']??null,
            'omma_card_expires' => $b['omma_card_expires']??null, 'state' => $b['state']??'OK',
            'address_line1' => $b['address_line1']??null, 'city' => $b['city']??null, 'zip' => $b['zip']??null,
        ];
        $id = Database::insert('contact', $data);
        return $this->json($response, ['id'=>$id, 'message'=>'Patient created'], 201);
    }

    public function verifyAge(Request $request, Response $response, array $args): Response
    {
        $c = Database::fetch("SELECT date_of_birth, omma_card_number, omma_card_expires FROM contact WHERE id = :id", ['id'=>$args['id']]);
        if (!$c) return $this->json($response, ['error'=>'Not found'], 404);
        $age = (new \DateTime($c['date_of_birth']))->diff(new \DateTime())->y;
        $cardValid = $c['omma_card_expires'] ? new \DateTime($c['omma_card_expires']) >= new \DateTime() : false;
        return $this->json($response, ['age'=>$age, 'is_adult'=>$age>=18, 'card_valid'=>$cardValid, 'card_expires'=>$c['omma_card_expires']]);
    }

    private function json(Response $r, $d, int $s=200): Response { $r->getBody()->write(json_encode($d)); return $r->withHeader('Content-Type','application/json')->withStatus($s); }
}
