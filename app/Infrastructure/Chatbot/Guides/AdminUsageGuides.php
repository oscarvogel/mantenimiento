<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas de Administración de la empresa (usuarios y sucursales).
 *
 * El contenido sale de UsersAdminPage.vue, BranchesAdminPage.vue y las rutas
 * declaradas en app/Config/Routes.php. Son pantallas del Administrador de
 * empresa: el Superadministrador global no entra al Centro de Operaciones.
 */
final class AdminUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'maintenance';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->usersGuide(),
            $this->branchesGuide(),
        ];
    }

    private function usersGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'admin.usuarios',
            module: 'maintenance',
            title: 'Crear usuarios, asignar accesos y restablecer contraseñas',
            whenToUse: 'Cuando un administrador de empresa debe dar de alta un usuario del sistema, cambiarle el rol o las sucursales autorizadas, o restablecerle la contraseña porque la olvidó. No usar para crear el registro de personal/chofer (eso es Empleados).',
            summary: 'La cuenta de acceso es distinta del legajo de empleado: primero se crea la cuenta, después se le asignan rol y sucursales, y la contraseña se puede restablecer desde la misma pantalla.',
            steps: [
                'Entrá a Administración → Usuarios (requiere permiso de visualización de usuarios).',
                'Con «Nuevo usuario» creá la cuenta y presioná «Guardar cuenta».',
                'En el acceso del usuario asigná el rol y las sucursales autorizadas, y confirmá con «Guardar acceso» (el sistema pide confirmación).',
                'Para restablecer la contraseña, usá «Restablecer contraseña» en la cuenta: el sistema pide confirmación antes de cambiarla.',
                'Verificá que el usuario quede activo y pueda ingresar con el nuevo acceso.',
            ],
            requiredData: [
                'Los datos de la cuenta nueva (nombre y email de acceso)',
                'El rol (por ejemplo Administrador, Responsable, Técnico u operador, Consulta)',
                'Las sucursales autorizadas para ese usuario',
            ],
            preconditions: [
                'Estas pantallas son del Administrador de empresa dentro de su propia empresa: no se crean usuarios de otra empresa.',
                'Crear cuentas y asignar accesos requiere los permisos de edición de usuarios y de roles.',
                'El rol define los permisos: un usuario con rol de consulta no puede hacer altas aunque tenga cuenta.',
            ],
            commonBlocks: [
                'Sin los permisos de usuarios/roles la pantalla es de solo lectura o no aparece el alta.',
                'Guardar el acceso pide confirmación: si cancelás, el rol y las sucursales quedan como estaban.',
                'Restablecer la contraseña invalida la anterior: el usuario debe ingresar con la nueva.',
            ],
            menuPath: 'Administración → Usuarios',
            routePath: 'administracion/usuarios',
            routeLabel: 'Ir a usuarios',
            permission: 'usuarios.ver',
            relatedKeys: ['admin.sucursales', 'empleados.alta'],
            actionPermission: 'usuarios.editar',
        );
    }

    private function branchesGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'admin.sucursales',
            module: 'maintenance',
            title: 'Crear y editar sucursales de la empresa',
            whenToUse: 'Cuando hay que dar de alta una sucursal nueva (base, taller o depósito) o corregir sus datos de contacto y alertas. No usar para asignar técnicos a una sucursal (eso se hace en el acceso del usuario).',
            summary: 'Cada sucursal es un ámbito de operación propio: equipos, lecturas, órdenes y usuarios se acotan por sucursal, con su email de alertas y su idioma de notificaciones.',
            steps: [
                'Entrá a Administración → Sucursales (requiere permiso de visualización de sucursales).',
                'Con «Nueva sucursal» cargá el nombre (obligatorio) y, si aplica, código, dirección y email de alertas.',
                'Definí el idioma de las notificaciones de la sucursal y el estado.',
                'Guardá: la sucursal queda disponible para asignar equipos, usuarios y operaciones.',
                'Para corregir datos, editá la sucursal desde el listado y guardá los cambios.',
            ],
            requiredData: [
                'El nombre de la sucursal (obligatorio)',
            ],
            preconditions: [
                'Crear y editar sucursales requiere el permiso de edición de sucursales; el Administrador de empresa lo tiene por defecto.',
                'Las sucursales pertenecen a la empresa del administrador: no se ven ni se crean sucursales de otra empresa.',
            ],
            commonBlocks: [
                'Sin el nombre la sucursal no se guarda: es el único campo marcado requerido.',
                'Si una sucursal no aparece al crear un equipo, revisá que exista y que tu usuario tenga acceso a ella.',
            ],
            menuPath: 'Administración → Sucursales → Nueva sucursal',
            routePath: 'administracion/sucursales',
            routeLabel: 'Ir a sucursales',
            permission: 'sucursales.ver',
            relatedKeys: ['admin.usuarios'],
            actionPermission: 'sucursales.editar',
        );
    }
}
