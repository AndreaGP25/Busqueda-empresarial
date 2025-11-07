<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/QueryParser.php';
require_once 'indexer.php';
require_once 'fulltext_search.php';

$ir_message = '';
$ir_error = '';
$resultadosIR = [];
$totalDocs = 0;
$queryInput = '';

if (isset($db_error) && $db_error) {
    $ir_error = $db_error;
} elseif ($conn) {
    $parser = new QueryParser($conn);
    $fullTextSearcher = new FullTextSearch($conn);
    
    $resN = $conn->query("SELECT COUNT(doc_id) AS N FROM documents");
    if ($resN) { 
        $totalDocs = $resN->fetch_assoc()["N"]; 
    }
}

// Lógica de subida de archivos
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file_upload'])) {
    $successCount = 0;
    foreach ($_FILES['file_upload']['error'] as $key => $error) {
        if ($error == UPLOAD_ERR_OK) {
            try {
                indexFile($conn, $_FILES['file_upload']['tmp_name'][$key], $_FILES['file_upload']['name'][$key]);
                $successCount++;
            } catch (Exception $e) {
                $ir_error .= "Error: " . htmlspecialchars($_FILES['file_upload']['name'][$key]) . ". " . $e->getMessage() . "<br>";
            }
        }
    }
    
    if ($successCount > 0) {
        $ir_message = "Se indexaron $successCount archivo(s).";
        $resN = $conn->query("SELECT COUNT(doc_id) AS N FROM documents");
        if ($resN) { 
            $totalDocs = $resN->fetch_assoc()["N"]; 
        }
    }
}

// Lógica de búsqueda
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['query']) && !empty($_POST['query'])) {
    $queryInput = $_POST['query'];
    $searchMethod = $_POST['search_method'] ?? 'inverted';
    
    if ($searchMethod === 'fulltext') {
        // Búsqueda FULLTEXT
        try {
            $fulltextResults = $fullTextSearcher->search($queryInput);
            
            foreach ($fulltextResults as $result) {
                $resultadosIR[] = [
                    'file_name' => $result['file_name'],
                    'file_path' => $result['file_path'],
                    'snippet' => $result['snippet'],
                    'similitud_coseno' => floatval($result['relevance_score']),
                    'search_method' => 'fulltext'
                ];
            }
            
        } catch (Exception $e) {
            $ir_error = "Error FULLTEXT: " . $e->getMessage();
        }
    } else {
        // Búsqueda ÍNDICE INVERTIDO (tu código original)
        $queryTerms = $parser->getIRTerms($queryInput);
        
        if ($totalDocs > 0 && !empty($queryTerms)) {
            // ... (MANTÉN TODO TU CÓDIGO ORIGINAL DE BÚSQUEDA POR ÍNDICE INVERTIDO AQUÍ)
            // Esto incluye toda la lógica de TF-IDF, coseno, etc.
            
            // EJEMPLO SIMPLIFICADO - REEMPLAZA CON TU CÓDIGO COMPLETO:
            $sql = "SELECT d.doc_id, d.file_name, d.file_path, d.normalized_text 
                    FROM documents d 
                    WHERE d.normalized_text LIKE '%" . $conn->real_escape_string($queryTerms[0]) . "%' 
                    LIMIT 10";
            $res = $conn->query($sql);
            
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $resultadosIR[] = [
                        'file_name' => $row['file_name'],
                        'file_path' => $row['file_path'],
                        'snippet' => substr($row['normalized_text'], 0, 50) . '...',
                        'similitud_coseno' => 0.5, // Ejemplo
                        'search_method' => 'inverted'
                    ];
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Motor de Búsqueda - FULLTEXT vs Índice Invertido</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <div class="container">
        <h1>🔍 Motor de Búsqueda - Comparación FULLTEXT</h1>
        
        <div class="form-group">
            <h2>1. Cargar Archivos de Texto</h2>
            <?php if ($ir_message): ?> 
                <div class="success-message"><?=$ir_message?></div>
            <?php endif; ?>
            <?php if ($ir_error): ?> 
                <div class="error"><?=$ir_error?></div>
            <?php endif; ?>
            
            <form action="index.php" method="post" enctype="multipart/form-data">
                <label>Seleccionar Archivos .txt:</label>
                <input type="file" name="file_upload[]" multiple accept=".txt" required>
                <button type="submit">Subir e Indexar</button>
            </form>
            
            <p style="text-align: center; margin-top: 10px;">
                <strong>Documentos indexados:</strong> <?= $totalDocs ?>
            </p>
        </div>
        
        <hr>
        
        <div class="form-group">
            <h2>2. Buscar en los Documentos</h2>
            <form action="index.php" method="post">
                <input type="text" name="query" placeholder="Ej: python AND CADENA(machine learning) OR PATRON(data)" 
                       value="<?= htmlspecialchars($queryInput) ?>">
                
                <div style="text-align: center; margin: 15px 0;">
                    <label>
                        <input type="radio" name="search_method" value="inverted" checked> 
                        Índice Invertido (TF-IDF)
                    </label>
                    <label style="margin-left: 20px;">
                        <input type="radio" name="search_method" value="fulltext"> 
                        MySQL FULLTEXT
                    </label>
                </div>
                
                <button type="submit">🔍 Buscar</button>
            </form>
        </div>
        
        <?php if (!empty($resultadosIR)): ?>
            <h2>📊 Resultados 
                (<?= ($resultadosIR[0]['search_method'] ?? 'inverted') === 'fulltext' ? 'MySQL FULLTEXT' : 'Índice Invertido' ?>)
            </h2>
            <table>
                <tr>
                    <th>Archivo</th>
                    <th>Fragmento</th>
                    <th>Relevancia</th>
                    <th>Método</th>
                    <th>Descarga</th>
                </tr>
                <?php foreach ($resultadosIR as $doc): ?>
                <tr>
                    <td><?= htmlspecialchars($doc['file_name']) ?></td>
                    <td><?= htmlspecialchars($doc['snippet']) ?></td>
                    <td><?= number_format($doc['similitud_coseno'], 6) ?></td>
                    <td><?= $doc['search_method'] === 'fulltext' ? 'FULLTEXT' : 'TF-IDF' ?></td>
                    <td><a href="<?= htmlspecialchars($doc['file_path']) ?>" class="download-link" download>📥 Descargar</a></td>
                </tr>
                <?php endforeach; ?>
            </table>
        <?php elseif($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['query'])): ?>
            <p style="text-align: center; color: #888;">No se encontraron resultados para: <strong><?= htmlspecialchars($_POST['query']) ?></strong></p>
        <?php endif; ?>
    </div>
</body>
</html>