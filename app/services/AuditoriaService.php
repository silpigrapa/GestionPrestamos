<?php

declare(strict_types=1);

function registrarAuditoria(
    PDO $pdo,
    string $tabla,
    int $registroId,
    ?int $usuarioId,
    string $accion,
    string $detalle
): void {
    $statement = $pdo->prepare(
        'INSERT INTO auditoria
            (tabla_afectada, id_registro, id_usuario_accion, accion, detalle)
         VALUES
            (:tabla, :registro_id, :usuario_id, :accion, :detalle)'
    );
    $statement->execute([
        'tabla' => $tabla,
        'registro_id' => $registroId,
        'usuario_id' => $usuarioId,
        'accion' => $accion,
        'detalle' => $detalle,
    ]);
}
