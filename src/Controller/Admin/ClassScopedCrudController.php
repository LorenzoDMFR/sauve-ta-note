<?php

namespace App\Controller\Admin;

use App\Entity\SchoolClass;
use App\Entity\User;
use App\School\ClassContext;
use App\Security\ClassVoter;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;

/**
 * Admin screens of elements that belong to a class: a class admin only sees and
 * edits the elements of the classes they manage, a school admin sees everything.
 *
 * @template TEntity of object
 *
 * @extends AbstractCrudController<TEntity>
 */
abstract class ClassScopedCrudController extends AbstractCrudController
{
    public function __construct(protected readonly ClassContext $classes)
    {
    }

    /** DQL path to the class of an element, from the alias "entity" (joins added by joinToClass()). */
    protected function classPath(): string
    {
        return 'entity.schoolClass';
    }

    protected function joinToClass(QueryBuilder $qb): QueryBuilder
    {
        return $qb;
    }

    public function configureCrud(Crud $crud): Crud
    {
        // Checked for every line, detail page, edit and deletion.
        return $crud->setEntityPermission(ClassVoter::MANAGE);
    }

    public function configureFilters(Filters $filters): Filters
    {
        return count($this->classes->managed()) > 1 && 'entity.schoolClass' === $this->classPath()
            ? $filters->add('schoolClass')
            : $filters;
    }

    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        $qb = $this->joinToClass(parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters));
        $user = $this->getUser();
        if ($user instanceof User && !$user->isAdmin()) {
            $managed = $this->classes->managed($user);
            $qb->andWhere([] === $managed ? '1 = 0' : $this->classPath().' IN (:managedClasses)');
            if ([] !== $managed) {
                $qb->setParameter('managedClasses', $managed);
            }
        }

        return $qb;
    }

    /** "Classe" field: only the classes this admin manages can be chosen. */
    protected function classField(string $label = 'Classe'): AssociationField
    {
        $managed = $this->classes->managed();

        return AssociationField::new('schoolClass', $label)
            ->setQueryBuilder(static fn (QueryBuilder $qb): QueryBuilder => $qb
                ->andWhere([] === $managed ? '1 = 0' : 'entity IN (:managed)')
                ->setParameter('managed', $managed)
                ->orderBy('entity.isArchived', 'ASC')
                ->addOrderBy('entity.name', 'ASC'));
    }

    /** New elements go to the class shown in the class menu (when the admin manages it). */
    protected function defaultClass(): ?SchoolClass
    {
        $managed = $this->classes->managed();
        $current = $this->classes->current();

        return in_array($current, $managed, true) ? $current : ($managed[0] ?? null);
    }
}
