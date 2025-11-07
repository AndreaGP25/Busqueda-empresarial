<?php
$host = 'localhost';
$user = 'root';
$password = '';
$database = 'motor_busqueda_fulltext';
$db_error = '';

try {
    $conn = new mysqli($host, $user, $password);
    
    if ($conn->connect_error) {
        throw new Exception("Error de conexión MySQL: " . $conn->connect_error);
    }
    
    if (!$conn->query("CREATE DATABASE IF NOT EXISTS $database")) {
        throw new Exception("Error creando base de datos: " . $conn->error);
    }
    
    if (!$conn->select_db($database)) {
        throw new Exception("Error seleccionando base de datos: " . $conn->error);
    }
    
    // Crear tablas con FULLTEXT
    $sqls = [
        "CREATE TABLE IF NOT EXISTS documents (
            doc_id INT AUTO_INCREMENT PRIMARY KEY,
            file_name VARCHAR(255) NOT NULL,
            file_path VARCHAR(500) NOT NULL,
            total_terms INT NOT NULL,
            uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            normalized_text LONGTEXT,
            full_text LONGTEXT,
            FULLTEXT(full_text)
        ) ENGINE=InnoDB",
        
        "CREATE TABLE IF NOT EXISTS dictionary (
            term_id INT AUTO_INCREMENT PRIMARY KEY,
            term_index VARCHAR(255) NOT NULL UNIQUE,
            doc_count INT NOT NULL DEFAULT 0,
            total_frequency INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB",
        
        "CREATE TABLE IF NOT EXISTS postings (
            posting_id INT AUTO_INCREMENT PRIMARY KEY,
            term_id INT NOT NULL,
            doc_id INT NOT NULL,
            term_frequency INT NOT NULL,
            snippet VARCHAR(100),
            positions JSON,
            FOREIGN KEY (term_id) REFERENCES dictionary(term_id) ON DELETE CASCADE,
            FOREIGN KEY (doc_id) REFERENCES documents(doc_id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    ];
    
    foreach ($sqls as $sql) {
        if (!$conn->query($sql)) {
            throw new Exception("Error creando tabla: " . $conn->error);
        }
    }
    
    $conn->set_charset("utf8mb4");
    
} catch (Exception $e) {
    $db_error = $e->getMessage();
    $conn = null;
}
?>