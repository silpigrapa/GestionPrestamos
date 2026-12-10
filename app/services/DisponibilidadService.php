<?php

declare(strict_types=1);

function unidadesDisponiblesEnPeriodo(
    PDO $pdo,
    int $objectId,
    int $total,
    int $currentlyAvailable,
    DateTimeImmutable $requestedStart,
    DateTimeImmutable $requestedEnd
): int {
    $currentLoansStatement = $pdo->prepare(
        "SELECT COALESCE(SUM(d.cantidad), 0)
         FROM detalle_prestamos d
         INNER JOIN prestamos p ON p.id = d.id_prestamo
         WHERE d.id_objeto = :id_objeto
           AND d.estado_item IN ('prestado', 'vencido')
           AND p.estado IN ('activo', 'vencido')
           AND d.deleted_at IS NULL
           AND p.deleted_at IS NULL"
    );
    $currentLoansStatement->execute(['id_objeto' => $objectId]);
    $currentlyLoaned = (int) $currentLoansStatement->fetchColumn();
    $underRepair = max(0, $total - $currentlyAvailable - $currentlyLoaned);
    $capacity = max(0, $total - $underRepair);

    $bookingsStatement = $pdo->prepare(
        "SELECT p.estado, p.fecha_prestamo, p.fecha_inicio_prevista,
                p.fecha_prevista_devolucion, d.cantidad
         FROM detalle_prestamos d
         INNER JOIN prestamos p ON p.id = d.id_prestamo
         WHERE d.id_objeto = :id_objeto
           AND d.estado_item IN ('reservado', 'prestado', 'vencido')
           AND p.estado IN ('reservado', 'activo', 'vencido')
           AND d.deleted_at IS NULL
           AND p.deleted_at IS NULL"
    );
    $bookingsStatement->execute(['id_objeto' => $objectId]);
    $startTimestamp = $requestedStart->getTimestamp();
    $endTimestamp = $requestedEnd->getTimestamp();
    $events = [];

    foreach ($bookingsStatement->fetchAll() as $booking) {
        $bookingStart = new DateTimeImmutable(
            $booking['estado'] === 'reservado'
                ? $booking['fecha_inicio_prevista']
                : $booking['fecha_prestamo']
        );
        $bookingEnd = new DateTimeImmutable($booking['fecha_prevista_devolucion']);
        if (
            $booking['estado'] === 'vencido'
            || ($booking['estado'] === 'activo' && $bookingEnd < new DateTimeImmutable())
        ) {
            $bookingEnd = $requestedEnd;
        }

        $overlapStart = max($startTimestamp, $bookingStart->getTimestamp());
        $overlapEnd = min($endTimestamp, $bookingEnd->getTimestamp());
        if ($overlapStart >= $overlapEnd) {
            continue;
        }

        $quantity = (int) $booking['cantidad'];
        $events[] = [$overlapStart, $quantity];
        $events[] = [$overlapEnd, -$quantity];
    }

    usort($events, static function (array $left, array $right): int {
        return $left[0] <=> $right[0] ?: $left[1] <=> $right[1];
    });

    $booked = 0;
    $maximumBooked = 0;
    foreach ($events as [, $change]) {
        $booked += $change;
        $maximumBooked = max($maximumBooked, $booked);
    }

    return max(0, $capacity - $maximumBooked);
}
