<?php

declare(strict_types=1);

namespace Modules\Core\Navigation;

/**
 * The menu in Spanish (PW1, specs/core/17): every brokerage menu group and item, so people who chose Spanish see the
 * whole menu, the phone bar and search in Spanish, not only the simple view. A test keeps this list complete. The HQ
 * console stays in English.
 */
final class NavWords
{
    public const GROUPS = [
        'Overview' => 'Inicio', 'Grow' => 'Crecer', 'Run' => 'Operar', 'Finance' => 'Finanzas', 'Protect' => 'Proteger', 'Know' => 'Aprender',
        'Brokerage' => 'Correduría', 'People' => 'Personas', 'Compensation' => 'Compensación', 'Settings' => 'Ajustes',
        // UX1: the brokerage's main menus.
        'Home' => 'Inicio', 'Leads and clients' => 'Prospectos y clientes', 'Listings' => 'Propiedades', 'Marketing' => 'Mercadeo', 'Deals' => 'Operaciones',
        'Money' => 'Dinero', 'Reports' => 'Informes', 'Team' => 'Equipo',
        // MN3: the main menus.
        // UX2 (sprint 5): an agent's main menus.
        'My website' => 'Mi sitio web', 'Learn and help' => 'Aprender y ayuda', 'My money' => 'Mi dinero',
        'Dashboard' => 'Panel', 'CRM' => 'CRM', 'Website & IDX' => 'Sitio web e IDX', 'Agents' => 'Agentes', 'Commissions' => 'Comisiones', 'My commissions' => 'Mis comisiones',
        'Accounting' => 'Contabilidad', 'Training' => 'Capacitación',
        // MN2
        'Transactions' => 'Transacciones', 'Website' => 'Sitio web', 'Brokerage setup' => 'Configuración de la correduría', 'Compliance' => 'Cumplimiento',
        'Getting started' => 'Primeros pasos', 'My account' => 'Mi cuenta',
    ];

    /** MN3: section labels inside a main menu. */
    public const SECTIONS = ['Money in and out' => 'Dinero que entra y sale', 'Books' => 'Libros contables', 'Trust, tax and audit' => 'Fideicomiso, impuestos y auditoría',
        'Brokerage' => 'Correduría', 'Billing' => 'Facturación', 'Compliance' => 'Cumplimiento', 'Apps' => 'Aplicaciones', 'Getting started' => 'Primeros pasos', 'My account' => 'Mi cuenta', 'More' => 'Más',
        // UX2: the groups under "More…".
        'Reports' => 'Informes', 'Daily work' => 'Trabajo diario', 'Find more people' => 'Encontrar más personas', 'Keep it clean' => 'Mantener en orden', 'Setup' => 'Configuración',
        'Keep files safe' => 'Archivos seguros', 'Helpers' => 'Ayudantes', 'Listing tools' => 'Herramientas de propiedades', 'More ways to reach people' => 'Más formas de llegar',
        'Check and improve' => 'Revisar y mejorar', 'More for your site' => 'Más para tu sitio', 'Your own page' => 'Tu propia página', 'People' => 'Personas', 'Recruiting' => 'Reclutamiento',
        'Commissions' => 'Comisiones', 'Your own money' => 'Tu dinero', 'Your plan' => 'Tu plan', 'Other pages' => 'Otras páginas', 'More pages' => 'Más páginas'];

    public const ES = [
        // UX2
        'My network tree' => 'Árbol de mi red', 'My page' => 'Mi página', 'Designs' => 'Diseños', 'Landing pages' => 'Páginas de aterrizaje', 'Brand and colors' => 'Marca y colores',
        // MN3
        'All transactions' => 'Todas las transacciones', 'Compliance review' => 'Revisión de cumplimiento', 'Checklists' => 'Listas de verificación', 'Forms and e-sign' => 'Formularios y firma',
        'Campaigns' => 'Campañas', 'Movewise leads' => 'Prospectos de Movewise', 'Database health' => 'Salud de la base de datos', 'MLS search' => 'Búsqueda MLS', 'My listings' => 'Mis propiedades',
        'Licenses and onboarding' => 'Licencias e incorporación', 'License expiry dates' => 'Vencimiento de licencias', 'Retention' => 'Retención', 'Training' => 'Capacitación', 'Commission plans' => 'Planes de comisión',
        'Website assistant' => 'Asistente del sitio web', 'MLS / IDX' => 'MLS / IDX', 'Referral network settings' => 'Ajustes de la red de referidos', 'Plans and fees' => 'Planes y cargos',
        'My transactions' => 'Mis transacciones',
        // MN2
        'Website builder' => 'Creador de sitio web', 'Blog' => 'Blog', 'Photos and videos' => 'Fotos y videos', 'Communities' => 'Comunidades',
        'Transaction settings' => 'Ajustes de transacciones', 'Listings board' => 'Tablero de propiedades', 'Money coming in' => 'Dinero por cobrar',
        'Playbooks' => 'Guías de pasos', 'Vendors' => 'Proveedores', 'Compliance checklists' => 'Listas de cumplimiento', 'Bring over old files' => 'Traer archivos anteriores',
        "Today's 10" => 'Los 10 de hoy', 'Call list' => 'Lista de llamadas', 'Messages' => 'Mensajes', 'Ally assistant' => 'Asistente Ally', 'Access review' => 'Revisión de accesos', 'Adjustments' => 'Ajustes contables',
        'Ads' => 'Anuncios', 'Agent activity' => 'Actividad de agentes', 'Agent billing' => 'Cobros a agentes', 'Agent database' => 'Base de agentes',
        'Agent plans' => 'Planes para agentes', 'Ally Studio' => 'Ally Studio', 'Appointments' => 'Citas', 'Approvals' => 'Aprobaciones', 'Apps' => 'Aplicaciones',
        'Audit log' => 'Registro de auditoría', 'Audit pack' => 'Paquete de auditoría', 'Automations' => 'Automatizaciones', 'Bank reconciliation' => 'Conciliación bancaria',
        'Billing' => 'Facturación', 'Bills' => 'Facturas por pagar', 'Brand voice' => 'Voz de la marca', 'AI blog writer' => 'Redactor de blog con IA', 'Books (QuickBooks, Xero)' => 'Contabilidad (QuickBooks, Xero)', 'Bring your old files' => 'Traiga sus archivos',
        'Business planner' => 'Plan de negocio', 'Buyer demand' => 'Demanda de compradores', 'CMA and estimates' => 'CMA y estimaciones', 'Chart of accounts' => 'Plan de cuentas',
        'Contacts' => 'Contactos', 'Credits' => 'Créditos', 'Custom fields' => 'Campos personalizados', 'Dashboard' => 'Panel', 'Database' => 'Base de datos', 'Deals' => 'Operaciones',
        'Directory' => 'Directorio', 'Fair Housing' => 'Vivienda justa', 'Features and seats' => 'Funciones y licencias', 'Fees' => 'Cargos', 'Forms' => 'Formularios',
        'Funnels' => 'Embudos', 'Game plan' => 'Plan de juego', 'Guided setup' => 'Configuración guiada', 'Help' => 'Ayuda', 'Suggest an idea' => 'Sugerir una idea', 'Inbox' => 'Bandeja de entrada',
        'Invoices' => 'Facturas', 'Journals' => 'Asientos', 'Keeping agents' => 'Retener agentes', 'Leads' => 'Prospectos', 'Learn' => 'Aprender', 'List-IQ' => 'List-IQ',
        'Licenses' => 'Licencias', 'Listings' => 'Propiedades', 'MLS' => 'MLS', 'Marketing check' => 'Revisión de marketing', 'Money received' => 'Dinero recibido', 'Month-end close' => 'Cierre de mes',
        'Movewise' => 'Movewise', 'My assistants' => 'Mis asistentes', 'My availability' => 'Mi disponibilidad', 'My licenses and onboarding' => 'Mis licencias e incorporación', 'My money' => 'Mi dinero',
        'My numbers' => 'Mis números', 'My plan' => 'Mi plan', 'My website' => 'Mi sitio web', 'My blog' => 'Mi blog', 'Numbers' => 'Números', 'Offices and teams' => 'Oficinas y equipos',
        'Outreach' => 'Contacto masivo', 'Outside services' => 'Servicios externos', 'Partner earnings' => 'Ganancias de socio', 'Payouts' => 'Pagos', 'People' => 'Personas',
        'Plans' => 'Planes', 'Policies' => 'Políticas', 'Privacy requests' => 'Solicitudes de privacidad', 'Postcards' => 'Postales', 'Profit and loss' => 'Pérdidas y ganancias', 'Profitability' => 'Rentabilidad',
        'Prospector' => 'Buscador de vendedores', 'Ready-made library' => 'Biblioteca lista', 'Recruiting' => 'Reclutamiento', 'Refer a brokerage' => 'Recomendar una correduría',
        'Refer an agent' => 'Recomendar un agente', 'Pipelines' => 'Embudos de venta', 'Lead routing' => 'Reparto de clientes potenciales', 'Referral network' => 'Red de referidos', 'Reports' => 'Informes', 'Revenue share' => 'Participación de ingresos',
        'Review queue' => 'Cola de revisión', 'Reviews' => 'Reseñas', 'RightAlly credits' => 'Créditos RightAlly', 'Risk' => 'Riesgo', 'Roles' => 'Funciones',
        'Roster and compliance' => 'Plantilla y cumplimiento', 'Commission calculator' => 'Calculadora de comisiones', 'Ranks' => 'Rangos', 'Join page' => 'Página para unirse', 'Recruiters' => 'Reclutadores', 'Pipeline' => 'Embudo de ventas', 'Opportunities' => 'Oportunidades', 'Network tree' => 'Árbol de la red', 'My network' => 'Mi red', 'Overview' => 'Resumen', 'Payouts and bank' => 'Pagos y banco', 'My commission plan' => 'Mi plan de comisiones', 'My subscription' => 'Mi suscripción', 'Social posts' => 'Redes sociales', 'Support access' => 'Acceso de soporte',
        'Switch to RightAlly' => 'Cambiar a RightAlly', 'Tasks' => 'Tareas', 'Tax (1099)' => 'Impuestos (1099)', 'Team chat' => 'Chat del equipo', 'Today' => 'Hoy',
        'Transactions' => 'Transacciones', 'Trust reconciliation' => 'Conciliación de fideicomiso', 'Website' => 'Sitio web',
    ];

    /**
     * The menu in the person's language (English stays as it is).
     *
     * @param  list<array{key: string, label: string, items: list<array{title: string, href: string, icon: string, mobile: bool, section?: string, badge?: int, more?: string, about?: string, inside?: list<array{title: string, href: string, about: string}>}>}>  $menu
     * @return list<array{key: string, label: string, items: list<array{title: string, href: string, icon: string, mobile: bool, section?: string, badge?: int, more?: string, about?: string, inside?: list<array{title: string, href: string, about: string}>}>}>
     */
    public static function translate(array $menu, string $locale): array
    {
        if ($locale !== 'es') {
            return $menu;
        }

        return array_map(fn (array $group): array => ['label' => self::GROUPS[$group['label']] ?? $group['label'],
            'items' => array_map(fn (array $i): array => ['title' => self::ES[$i['title']] ?? $i['title']] + (isset($i['section']) ? ['section' => self::SECTIONS[$i['section']] ?? $i['section']] : [])
                + (isset($i['more']) ? ['more' => self::SECTIONS[$i['more']] ?? $i['more']] : []) + $i,
                $group['items'])] + $group, $menu);
    }
}
