<?php
function normalize($text) {
    $text = mb_strtolower($text, 'UTF-8');
    $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}

function indexFile($conn, $filePath, $fileName) {
    $uploadDir = 'uploaded_files/';
    
    if (!is_dir($uploadDir)) { 
        mkdir($uploadDir, 0777, true); 
    }
    
    $destination = $uploadDir . $fileName;
    
    if (file_exists($destination)) {
        throw new Exception("El archivo '$fileName' ya existe.");
    }
    
    if (!move_uploaded_file($filePath, $destination)) {
        throw new Exception("Error al mover el archivo.");
    }
    
    $mimeType = mime_content_type($destination);
    if (!in_array($mimeType, ['text/plain', 'application/octet-stream'])) {
        unlink($destination);
        throw new Exception("El archivo no es de texto válido.");
    }
    
    $fileContent = file_get_contents($destination);
    $normalizedContent = normalize($fileContent);
    $terms = explode(' ', $normalizedContent);
    $terms = array_filter($terms);
    
    if (empty($terms)) {
        unlink($destination);
        throw new Exception("El archivo está vacío después de normalización.");
    }
    
    // ✅ MODIFICADO: Ahora guarda full_text para FULLTEXT
    $fullText = $fileContent;
    $totalTerms = count($terms);
    $normalizedFullText = normalize($fileContent);
    
    $stmt = $conn->prepare("INSERT INTO documents (file_name, file_path, total_terms, normalized_text, full_text) VALUES (?, ?, ?, ?, ?)");
    $stmt->bind_param("ssiss", $fileName, $destination, $totalTerms, $normalizedFullText, $fullText);
    $stmt->execute();
    $docId = $conn->insert_id;
    $stmt->close();
    
    // ... (el resto de tu código de indexación original permanece igual)
    $termPositions = [];
    $termFrequency = [];
    $phrasesPositions = [];
    
    $position = 1;
    foreach ($terms as $term) {
        if (empty($term)) continue;
        
        if (!isset($termPositions[$term])) {
            $termPositions[$term] = [];
            $termFrequency[$term] = 0;
        }
        
        $termPositions[$term][] = $position;
        $termFrequency[$term]++;
        $position++;
    }
    
    $phraseLength = 4;
    for ($i = 0; $i < count($terms); $i++) {
        for ($len = 2; $len <= $phraseLength && ($i + $len) <= count($terms); $len++) {
            $phrase = implode(' ', array_slice($terms, $i, $len));
            if (!isset($phrasesPositions[$phrase])) {
                $phrasesPositions[$phrase] = [];
            }
            $phrasesPositions[$phrase][] = $i + 1;
        }
    }
    
    foreach ($termPositions as $term => $positions) {
        $termId = 0;
        $conn->begin_transaction();
        
        $stmt = $conn->prepare("SELECT term_id FROM dictionary WHERE term_index = ?");
        $stmt->bind_param("s", $term);
        $stmt->execute();
        $res = $stmt->get_result();
        $dictRow = $res->fetch_assoc();
        $stmt->close();
        
        $tf = $termFrequency[$term];
        
        if ($dictRow) {
            $termId = $dictRow['term_id'];
        } else {
            $stmt = $conn->prepare("INSERT INTO dictionary (term_index, doc_count, total_frequency) VALUES (?, 0, 0)");
            $stmt->bind_param("s", $term);
            $stmt->execute();
            $termId = $conn->insert_id;
            $stmt->close();
        }
        
        $termLower = mb_strtolower($term, 'UTF-8');
        $contentLower = mb_strtolower($fileContent, 'UTF-8');
        $charPos = mb_strpos($contentLower, $termLower);
        $snippet = '...';
        
        if ($charPos !== false) {
            $start = max(0, $charPos - 25);
            $snippet = trim(mb_substr($fileContent, $start, 50, 'UTF-8'));
            $snippet = str_replace(array("\n", "\r"), ' ', $snippet) . '...';
        }
        
        $positionsJson = json_encode($positions);
        $stmt = $conn->prepare("INSERT INTO postings (term_id, doc_id, term_frequency, snippet, positions) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("iiiss", $termId, $docId, $tf, $snippet, $positionsJson);
        $stmt->execute();
        $stmt->close();
        
        $stmt = $conn->prepare("UPDATE dictionary SET doc_count = doc_count + 1, total_frequency = total_frequency + ? WHERE term_id = ?");
        $stmt->bind_param("ii", $tf, $termId);
        $stmt->execute();
        $stmt->close();
        
        $conn->commit();
    }
}
?>