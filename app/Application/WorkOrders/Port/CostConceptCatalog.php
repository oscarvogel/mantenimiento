<?php

declare(strict_types=1);

namespace App\Application\WorkOrders\Port;

/**
 * Catálogo de conceptos de costo y plantillas por tipo de servicio.
 *
 * Responde el contexto de órdenes de trabajo. Todo acceso está scopeado por empresa:
 * un concepto de otra empresa se responde como inexistente, nunca como un error.
 */
interface CostConceptCatalog
{
    /**
     * @return list<array{id:int,nombre:string,categoria:string,unidad:string,importe_unitario:string,permite_editar_importe:bool,activo:bool}>
     */
    public function list(int $companyId, bool $onlyActive = true): array;

    /** @return array{id:int,nombre:string,categoria:string,unidad:string,importe_unitario:string,permite_editar_importe:bool,activo:bool}|null */
    public function find(int $companyId, int $conceptId): ?array;

    /**
     * @param list<int> $conceptIds
     *
     * @return array<int,array{id:int,nombre:string,categoria:string,unidad:string,importe_unitario:string,permite_editar_importe:bool,activo:bool}>
     */
    public function findMany(int $companyId, array $conceptIds): array;

    /** @param array<string,mixed> $data */
    public function create(int $companyId, int $actorUserId, array $data): int;

    /** @param array<string,mixed> $data */
    public function update(int $companyId, int $conceptId, int $actorUserId, array $data): void;

    public function setActive(int $companyId, int $conceptId, int $actorUserId, bool $active): void;

    /**
     * Conceptos precargados de un tipo de servicio, en el orden en que se definieron.
     *
     * @return list<array{concepto_id:int,nombre:string,categoria:string,unidad:string,importe_unitario:string,cantidad:string,permite_editar_importe:bool,activo:bool}>
     */
    public function template(int $companyId, int $serviceTypeId): array;

    /**
     * Reemplaza la plantilla completa de un tipo de servicio.
     *
     * @param list<array{concepto_id:int,cantidad:string}> $lines
     */
    public function replaceTemplate(int $companyId, int $serviceTypeId, array $lines): void;
}
