<?php

namespace App\Controller\Admin;

use App\Entity\TutoringRequest;
use App\Enum\RequestStatus;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;

/**
 * Read-only: requests only change through the site, so that emails are sent.
 *
 * @extends ClassScopedCrudController<TutoringRequest>
 */
final class TutoringRequestCrudController extends ClassScopedCrudController
{
    protected function classPath(): string
    {
        return 'requestSlot.schoolClass';
    }

    protected function joinToClass(QueryBuilder $qb): QueryBuilder
    {
        return $qb->join('entity.slot', 'requestSlot');
    }

    public static function getEntityFqcn(): string
    {
        return TutoringRequest::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return parent::configureCrud($crud)->setEntityLabelInSingular('Demande')->setEntityLabelInPlural('Demandes')->setDefaultSort(['createdAt' => 'DESC']);
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions->add(Crud::PAGE_INDEX, Action::DETAIL)->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE);
    }

    public function configureFields(string $pageName): iterable
    {
        yield AssociationField::new('slot', 'Créneau');
        yield AssociationField::new('subject', 'Matière');
        yield AssociationField::new('tutee', 'Tutoré');
        yield AssociationField::new('tutor', 'Tuteur');
        yield AssociationField::new('notions', 'Notions demandées')->onlyOnDetail();
        yield ChoiceField::new('status', 'Statut')->setChoices(array_combine(
            array_map(static fn (RequestStatus $s): string => $s->label(), RequestStatus::cases()),
            RequestStatus::cases(),
        ));
        // The message is private (tutee and tutor only): not shown here on purpose.
        yield DateTimeField::new('createdAt', 'Envoyée le')->setTimezone('Europe/Paris');
    }
}
