<?php
class Token {
    public $type;
    public $value;
    function __construct($type, $value) {
        $this->type = $type;
        $this->value = $value;
    }
}

class Lexer {
    private $input;
    private $pos = 0;

    private $patterns = [
        'AND'    => '/\bAND\b/i',
        'OR'     => '/\bOR\b/i',
        'CADENA' => '/^CADENA\s*\(([^)]*)\)/i',
        'PATRON' => '/^PATRON\s*\(([^)]*)\)/i',
        'WORD'   => '/[a-zA-Z0-9_áéíóúÁÉÍÓÚñÑ]+/u',
        'SPACE'  => '/\s+/',
    ];

    function __construct($input) {
        $this->input = $input;
    }

    function getTokens() {
        $tokens = [];
        while ($this->pos < strlen($this->input)) {
            $substr = substr($this->input, $this->pos);
            $matched = false;

            foreach ($this->patterns as $type => $regex) {
                if (preg_match($regex, $substr, $m, PREG_OFFSET_CAPTURE) && $m[0][1] == 0) {
                    if ($type !== 'SPACE') {
                        if (in_array($type, ['CADENA', 'PATRON'])) {
                            $tokens[] = new Token($type, trim($m[1][0]));
                        } else {
                            $tokens[] = new Token(strtoupper($type), $m[0][0]);
                        }
                    }
                    $this->pos += strlen($m[0][0]);
                    $matched = true;
                    break;
                }
            }

            if (!$matched) {
                throw new Exception("Error léxico en: " . $substr);
            }
        }
        return $tokens;
    }
}

class Parser {
    private $tokens;
    private $pos = 0;

    function __construct($tokens) {
        $this->tokens = $tokens;
    }

    private function peek() {
        return $this->tokens[$this->pos] ?? null;
    }

    private function eat($type) {
        $token = $this->peek();
        if (!$token || $token->type !== $type) {
            throw new Exception("Se esperaba $type, encontrado: " . ($token->type ?? "EOF"));
        }
        $this->pos++;
        return $token;
    }

    function parseConsulta() {
        $expr = $this->parseExpresion();
        return ["Consulta" => $expr];
    }

    function parseExpresion() {
        $left = $this->parseTerminos();
        while ($this->peek() && in_array($this->peek()->type, ["AND", "OR"])) {
            $op = $this->eat($this->peek()->type);
            $right = $this->parseTerminos();
            $left = ["Op" => $op->value, "Izq" => $left, "Der" => $right];
        }
        return $left;
    }

    function parseTerminos() {
        $terms = [];
        $terms[] = $this->parseTermino();

        while ($this->peek() && in_array($this->peek()->type, ["WORD", "CADENA", "PATRON"])) {
            $terms[] = $this->parseTermino();
        }

        // Unir varios términos con OR implícito
        $ast = $terms[0];
        for ($i = 1; $i < count($terms); $i++) {
            $ast = ["Op" => "OR", "Izq" => $ast, "Der" => $terms[$i]];
        }
        return $ast;
    }

    function parseTermino() {
        $token = $this->peek();
        if (!$token) throw new Exception("Se esperaba un término");

        if (in_array($token->type, ["WORD", "CADENA", "PATRON"])) {
            $token = $this->eat($token->type);
            return [
                "Termino" => $token->value,
                "Tipo" => $token->type
            ];
        }
        throw new Exception("Token inesperado: " . $token->type);
    }
}

class QueryParser {
    private $conn;
    public function __construct($conn = null) {
        $this->conn = $conn;
    }

    public function parse($query) {
        $lexer = new Lexer($query);
        $tokens = $lexer->getTokens();
        $parser = new Parser($tokens);
        return $parser->parseConsulta();
    }

    public function getIRTerms($query) {
        $query = mb_strtolower($query, 'UTF-8');
        $irTerms = [];

        // PATRON(...)
        preg_match_all('/PATRON\s*\(([^)]*)\)/ui', $query, $matches);
        foreach ($matches[1] as $patron) {
            $patron = trim($patron);
            // Agregar el marcador especial para patrones
            $irTerms[] = "PATRON:" . $patron;
        }

        // CADENA(...)
        preg_match_all('/CADENA\s*\(([^)]*)\)/ui', $query, $matches);
        foreach ($matches[1] as $cadena) {
            // Para CADENA, guardamos el término exacto sin dividirlo
            $irTerms[] = "CADENA:" . trim($cadena);
        }

        // Términos normales
        $temp = preg_replace('/(PATRON|CADENA)\s*\([^)]+\)/ui', '', $query);
        $temp = preg_replace('/\b(AND|OR)\b/ui', '', $temp);
        $tokens = preg_split('/\s+/', trim($temp));
        $tokens = array_filter($tokens, function($token) {
            return !empty(trim($token));
        });
        
        // Agregar los términos normales sin prefijo
        $irTerms = array_merge($irTerms, $tokens);

        return array_values(array_unique($irTerms));
    }

    public function matchPatron($patron, $text) {
        // Eliminar el prefijo "PATRON:" si existe
        $patron = preg_replace('/^PATRON:/', '', $patron);
        
        // Convertir el patrón en una expresión regular que busque el texto en cualquier parte
        $patron = str_replace(' ', '[^a-zA-Z0-9_áéíóúÁÉÍÓÚñÑ]*', preg_quote($patron, '/'));
        
        // Buscar el patrón en el texto normalizado
        return preg_match('/(' . $patron . ')/ui', $text);
    }

    public function extractPhrases($query) {
        $phrases = [];
        preg_match_all('/CADENA\s*\(([^)]*)\)/ui', $query, $matches, PREG_OFFSET_CAPTURE);
        
        foreach ($matches[1] as $match) {
            $phrase = trim($match[0]);
            if (!empty($phrase)) {
                $terms = preg_split('/\s+/', mb_strtolower($phrase, 'UTF-8'));
                $phrases[] = [
                    'original' => $phrase,
                    'terms' => $terms
                ];
            }
        }
        
        return $phrases;
    }

    public function verifyPhrase($phraseTerms, $matches) {
        // Si no hay términos en la frase o no hay coincidencias, retorna falso
        if (empty($phraseTerms) || empty($matches)) {
            return false;
        }

        // Obtener las posiciones de todos los términos de la frase
        $termPositions = [];
        foreach ($phraseTerms as $term) {
            if (isset($matches[$term])) {
                $positions = json_decode($matches[$term]['positions'], true);
                if ($positions) {
                    $termPositions[] = $positions;
                } else {
                    return false; // Si algún término no tiene posiciones, la frase no puede existir
                }
            } else {
                return false; // Si falta algún término, la frase no puede existir
            }
        }

        // Verificar si existe una secuencia consecutiva de posiciones
        if (count($termPositions) < 2) {
            return true; // Si solo hay un término, es válido
        }

        foreach ($termPositions[0] as $startPos) {
            $valid = true;
            for ($i = 1; $i < count($termPositions); $i++) {
                if (!in_array($startPos + $i, $termPositions[$i])) {
                    $valid = false;
                    break;
                }
            }
            if ($valid) {
                return true;
            }
        }

        return false;
    }

    // Cuenta cuántas veces aparece la frase (términos consecutivos) en el documento usando las posiciones
    public function countPhraseOccurrences($phraseTerms, $matches) {
        if (empty($phraseTerms) || empty($matches)) return 0;

        $termPositions = [];
        foreach ($phraseTerms as $term) {
            if (isset($matches[$term])) {
                $positions = json_decode($matches[$term]['positions'], true);
                if ($positions) {
                    $termPositions[] = $positions;
                } else {
                    return 0;
                }
            } else {
                return 0;
            }
        }

        if (count($termPositions) < 1) return 0;
        if (count($termPositions) == 1) return count($termPositions[0]);

        $count = 0;
        foreach ($termPositions[0] as $startPos) {
            $valid = true;
            for ($i = 1; $i < count($termPositions); $i++) {
                if (!in_array($startPos + $i, $termPositions[$i])) {
                    $valid = false;
                    break;
                }
            }
            if ($valid) $count++;
        }
        return $count;
    }
}
?>
