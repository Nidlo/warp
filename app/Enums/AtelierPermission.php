<?php

declare(strict_types=1);

namespace App\Enums;

enum AtelierPermission: string
{
    case ViewOrders = 'view_orders';
    case CreateOrders = 'create_orders';
    case AssignWork = 'assign_work';
    case SeePrice = 'see_price';
    case SeeCostBook = 'see_cost_book';
    case SeeMaterials = 'see_materials';
    case SeeComments = 'see_comments';
    case SeeInsights = 'see_insights';
    case ManageFinance = 'manage_finance';
    case ManageMembers = 'manage_members';
    case ManageRoles = 'manage_roles';
    case ManageTemplates = 'manage_templates';
}
