<?php

namespace App\Controller\Admin;

use App\Entity\AdminLog;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;

/**
 * The admin history, read only. A class admin sees the history of their classes,
 * a school admin everything (including the lines about classes themselves).
 *
 * @extends ClassScopedCrudController<AdminLog>
 */
final class AdminLogCrudController extends ClassScopedCrudController
{
    public static function getEntityFqcn(): string
    {
        return AdminLog::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Action')->setEntityLabelInPlural('Historique des admins')
            ->setDefaultSort(['createdAt' => 'DESC'])
            ->setPaginatorPageSize(50)
            ->setSearchFields(['actorName', 'summary'])
            ->setHelp(Crud::PAGE_INDEX, 'Qui a fait quoi : créneaux, classes, comptes, listes, matières, notions et exports. Gardé un an.');
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->add(Crud::PAGE_INDEX, Action::DETAIL)->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE);
    }

    public function configureFilters(Filters $filters): Filters
    {
        return parent::configureFilters($filters)
            ->add(ChoiceFilter::new('action', 'Action')->setChoices(array_flip(AdminLog::ACTIONS)));
    }

    public function configureFields(string $pageName): iterable
    {
        yield DateTimeField::new('createdAt', 'Quand')->setTimezone('Europe/Paris')->setFormat('dd/MM/yyyy HH:mm');
        yield TextField::new('actorName', 'Qui');
        yield TextField::new('actionLabel', 'Action');
        yield TextField::new('summary', 'Détail');
        yield AssociationField::new('schoolClass', 'Classe');
        yield TextareaField::new('detailsText', 'Avant → après')->onlyOnDetail();
    }
}
