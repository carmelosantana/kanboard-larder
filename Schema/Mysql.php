<?php
namespace Kanboard\Plugin\Larder\Schema;

const VERSION = 1;

function version_1($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS larder_books (
        project_id INTEGER PRIMARY KEY,
        revision INTEGER NOT NULL,
        payload LONGTEXT NOT NULL,
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}
