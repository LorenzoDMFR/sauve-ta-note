<?php

namespace App\Controller\Admin;

use App\Entity\TutoringSlot;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * Read-only history. Slots are created and deleted from the planning (admin mode).
 *
 * @extends ClassScopedCrudController<TutoringSlot>
 */
final class TutoringSlotCrudController extends ClassScopedCrudController
{
    public static function getEntityFqcn(): string
    {
        return TutoringSlot::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)
            ->setEntityLabelInSingular('Créneau')->setEntityLabelInPlural('Créneaux')
            ->setDefaultSort(['startAt' => 'DESC'])
            ->setPageTitle(Crud::PAGE_INDEX, 'Créneaux (création et suppression depuis le planning)');
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->add(Crud::PAGE_INDEX, Action::DETAIL)->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE);
    }

    public function configureFields(string $pageName): iterable
    {
        yield AssociationField::new('schoolClass', 'Classe');
        yield DateTimeField::new('startAt', 'Début')->setTimezone('Europe/Paris');
        yield DateTimeField::new('endAt', 'Fin')->setTimezone('Europe/Paris');
        yield TextField::new('room', 'Salle');
        yield TextField::new('conflictNote', 'Conflit');
        yield BooleanField::new('conflictAcknowledged', 'Gardé malgré le conflit')->renderAsSwitch(false)->hideOnIndex();
        yield DateTimeField::new('cancelledAt', 'Supprimé le')->setTimezone('Europe/Paris');
        yield AssociationField::new('createdBy', 'Créé par');
    }
}
