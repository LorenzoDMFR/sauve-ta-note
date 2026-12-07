<?php

namespace App\Controller\Admin;

use App\Entity\CalendarEvent;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/** Read-only view of the imported timetable (replaced at every sync). */
final class CalendarEventCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return CalendarEvent::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setEntityLabelInSingular('Événement')->setEntityLabelInPlural('Événements du flux')
            ->setDefaultSort(['startAt' => 'ASC'])->setPaginatorPageSize(50);
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE);
    }

    public function configureFields(string $pageName): iterable
    {
        yield DateTimeField::new('startAt', 'Début')->setTimezone('Europe/Paris');
        yield DateTimeField::new('endAt', 'Fin')->setTimezone('Europe/Paris');
        yield TextField::new('kind', 'Type');
        yield TextField::new('subject', 'Matière');
        yield TextField::new('detail', 'Détail');
        yield TextField::new('room', 'Salle');
    }
}
