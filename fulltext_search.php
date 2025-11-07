<?php
class FullTextSearch {
    private $conn;
    
    public function __construct($conn) {
        $this->conn = $conn;
    }
    
    public function search($query) {
        $cleanedQuery = $this->prepareFulltextQuery($query);
        
        if (empty(trim($cleanedQuery))) {
            return [];
        }
        
        $escapedQuery = $this->conn->real_escape_string($cleanedQuery);
        
        //  Usar NATURAL LANGUAGE MODE para scoring correcto**
        $sql = "SELECT 
                doc_id,
                file_name,
                file_path,
                '' as snippet,
                MATCH(full_text) AGAINST('$escapedQuery' IN NATURAL LANGUAGE MODE) as relevance_score
            FROM documents 
            WHERE MATCH(full_text) AGAINST('$escapedQuery' IN NATURAL LANGUAGE MODE)
            ORDER BY relevance_score DESC
            LIMIT 50";
        
        $result = $this->conn->query($sql);
        
        if (!$result) {
            error_log("MySQL Error: " . $this->conn->error);
            return [];
        }
        
        $results = [];
        
        if ($result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                // Solo procesar si tiene un score significativo
                if ($row['relevance_score'] > 0.001) {
                    $row['snippet'] = $this->generateSnippet($row['doc_id'], $query);
                    $row['relevance_score'] = round($row['relevance_score'], 6);
                    $results[] = $row;
                }
            }
        }
        
        // **SI NO HAY RESULTADOS, intentar con BOOLEAN MODE como fallback**
        if (empty($results)) {
            $results = $this->fallbackBooleanSearch($cleanedQuery, $query);
        }
        
        return $results;
    }
    
    private function fallbackBooleanSearch($cleanedQuery, $originalQuery) {
        $escapedQuery = $this->conn->real_escape_string($cleanedQuery);
        
        $sql = "SELECT 
                doc_id,
                file_name,
                file_path,
                '' as snippet,
                -- Simular scoring para BOOLEAN MODE basado en frecuencia de términos
                (LENGTH(full_text) - LENGTH(REPLACE(LOWER(full_text), LOWER('{$this->extractMainTerm($cleanedQuery)}'), ''))) 
                / LENGTH('{$this->extractMainTerm($cleanedQuery)}') as relevance_score
            FROM documents 
            WHERE MATCH(full_text) AGAINST('$escapedQuery' IN BOOLEAN MODE)
            ORDER BY relevance_score DESC
            LIMIT 50";
        
        $result = $this->conn->query($sql);
        $results = [];
        
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $row['snippet'] = $this->generateSnippet($row['doc_id'], $originalQuery);
                // Normalizar el score manualmente
                $row['relevance_score'] = $this->normalizeManualScore($row['relevance_score']);
                $results[] = $row;
            }
        }
        
        return $results;
    }
    
    private function prepareFulltextQuery($query) {
        // Para NATURAL LANGUAGE MODE, mantener la consulta simple
        $query = mb_strtolower($query, 'UTF-8');
        
        // Remover operadores específicos que no son necesarios en NATURAL LANGUAGE
        $query = preg_replace('/(CADENA|PATRON)\s*\(([^)]+)\)/i', '$2', $query);
        $query = preg_replace('/\b(AND|OR|NOT)\b/i', ' ', $query);
        
        // Limpiar caracteres especiales
        $query = preg_replace('/[^\w\s]/u', ' ', $query);
        $query = preg_replace('/\s+/', ' ', $query);
        
        return trim($query);
    }
    
    private function generateSnippet($docId, $query) {
        $sql = "SELECT full_text FROM documents WHERE doc_id = ?";
        $stmt = $this->conn->prepare($sql);
        $stmt->bind_param("i", $docId);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result && $row = $result->fetch_assoc()) {
            $text = $row['full_text'];
            $searchTerms = $this->extractSearchTerms($query);
            
            foreach ($searchTerms as $term) {
                $term = trim($term);
                if (strlen($term) > 2) {
                    $pos = stripos($text, $term);
                    if ($pos !== false) {
                        $start = max(0, $pos - 25);
                        $snippet = substr($text, $start, 80);
                        return '...' . trim($snippet) . '...';
                    }
                }
            }
            
            // Si no encuentra términos específicos, mostrar inicio del texto
            return substr($text, 0, 80) . '...';
        }
        
        return '...';
    }
    
    private function extractSearchTerms($query) {
        $cleanQuery = preg_replace('/[^\w\s]/u', ' ', $query);
        $terms = explode(' ', $cleanQuery);
        return array_filter(array_map('trim', $terms), function($term) {
            return strlen($term) > 2;
        });
    }
    
    private function extractMainTerm($query) {
        $terms = $this->extractSearchTerms($query);
        return !empty($terms) ? $terms[0] : 'search';
    }
    
    private function normalizeManualScore($score) {
        // Normalizar scores manuales para que estén entre 0 y 1
        if ($score > 10) return 1.0;
        if ($score > 5) return 0.8;
        if ($score > 2) return 0.6;
        if ($score > 1) return 0.4;
        if ($score > 0.5) return 0.2;
        return 0.1;
    }
}
?>