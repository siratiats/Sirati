<?php

namespace App\Cv;

final class RegeneratedDocument
{
    /**
     * $document (one language, just generated) with the other language, entry ids and custom
     * sections of $existing. Every path that saves a regenerated CV needs this.
     */
    public static function keepExisting(CvDocument $document, CvDocument $existing, string $language): CvDocument
    {
        $mergeText = static fn (LocalizedText $current, LocalizedText $previous): LocalizedText => $language === 'en'
            ? new LocalizedText(
                ar: $current->ar !== '' ? $current->ar : $previous->ar,
                en: $current->en,
            )
            : new LocalizedText(
                ar: $current->ar,
                en: $current->en !== '' ? $current->en : $previous->en,
            );

        $mergeTexts = static function (array $current, array $previous) use ($mergeText): array {
            $merged = [];
            foreach ($current as $index => $item) {
                $merged[] = isset($previous[$index]) ? $mergeText($item, $previous[$index]) : $item;
            }

            return $merged;
        };

        $mergeByIdOrIndex = static function (?array $current, ?array $previous, callable $mergeItem): ?array {
            if ($current === null || $previous === null || $current === [] || $previous === []) {
                return $current;
            }

            $previousById = [];
            foreach ($previous as $item) {
                if (isset($item->id) && is_string($item->id) && $item->id !== '') {
                    $previousById[$item->id] = $item;
                }
            }

            $sameCount = count($current) === count($previous);
            $merged = [];
            foreach ($current as $index => $item) {
                $prior = null;
                if (isset($item->id) && is_string($item->id) && $item->id !== '' && isset($previousById[$item->id])) {
                    $prior = $previousById[$item->id];
                } elseif ($sameCount && isset($previous[$index])) {
                    $prior = $previous[$index];
                }
                $merged[] = $prior !== null ? $mergeItem($item, $prior) : $item;
            }

            return $merged;
        };

        $personal = new PersonalDetails(
            fullName: $mergeText($document->personal->fullName, $existing->personal->fullName),
            headline: $mergeText($document->personal->headline, $existing->personal->headline),
            email: $document->personal->email,
            phone: $document->personal->phone,
            linkedin: $document->personal->linkedin,
            location: $mergeText($document->personal->location, $existing->personal->location),
        );

        $customSections = $existing->customSections;
        if ($document->customSections !== null && $document->customSections !== []) {
            $sections = $existing->customSections ?? [];
            $existingTitles = array_map(
                static fn (CustomSection $section): string => mb_strtolower(trim($section->title->resolve($language))),
                $sections,
            );
            foreach ($document->customSections as $section) {
                $title = mb_strtolower(trim($section->title->resolve($language)));
                if ($title !== '' && in_array($title, $existingTitles, true)) {
                    continue;
                }
                $sections[] = $section;
            }
            $customSections = $sections;
        }

        return new CvDocument(
            schemaVersion: $document->schemaVersion,
            exportLanguage: $document->exportLanguage,
            personal: $personal,
            summary: $mergeText($document->summary, $existing->summary),
            experience: $mergeByIdOrIndex(
                $document->experience,
                $existing->experience,
                static fn (ExperienceEntry $cur, ExperienceEntry $prev): ExperienceEntry => new ExperienceEntry(
                    company: $mergeText($cur->company, $prev->company),
                    title: $mergeText($cur->title, $prev->title),
                    location: $mergeText($cur->location, $prev->location),
                    startDate: $cur->startDate,
                    endDate: $cur->endDate,
                    isCurrent: $cur->isCurrent,
                    bullets: $mergeTexts($cur->bullets, $prev->bullets),
                    narrative: $mergeText($cur->narrative, $prev->narrative),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            education: $mergeByIdOrIndex(
                $document->education,
                $existing->education,
                static fn (EducationEntry $cur, EducationEntry $prev): EducationEntry => new EducationEntry(
                    institution: $mergeText($cur->institution, $prev->institution),
                    degree: $mergeText($cur->degree, $prev->degree),
                    field: $mergeText($cur->field, $prev->field),
                    startDate: $cur->startDate,
                    endDate: $cur->endDate,
                    isCurrent: $cur->isCurrent,
                    narrative: $mergeText($cur->narrative, $prev->narrative),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            skills: $mergeByIdOrIndex(
                $document->skills,
                $existing->skills,
                static fn (Skill $cur, Skill $prev): Skill => new Skill(
                    name: $mergeText($cur->name, $prev->name),
                    level: $mergeText($cur->level, $prev->level),
                    category: $mergeText($cur->category, $prev->category),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            languages: $mergeByIdOrIndex(
                $document->languages,
                // By language: the AI reorders, drops and adds entries, so positions mean nothing.
                SpokenLanguages::align($document->languages, $existing->languages),
                static fn (LanguageSkill $cur, LanguageSkill $prev): LanguageSkill => new LanguageSkill(
                    name: $mergeText($cur->name, $prev->name),
                    level: $mergeText($cur->level, $prev->level),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            certifications: $mergeByIdOrIndex(
                $document->certifications,
                $existing->certifications,
                static fn (Certification $cur, Certification $prev): Certification => new Certification(
                    name: $mergeText($cur->name, $prev->name),
                    issuer: $mergeText($cur->issuer, $prev->issuer),
                    date: $cur->date,
                    expiryDate: $cur->expiryDate,
                    narrative: $mergeText($cur->narrative, $prev->narrative),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            projects: $mergeByIdOrIndex(
                $document->projects,
                $existing->projects,
                static fn (Project $cur, Project $prev): Project => new Project(
                    name: $mergeText($cur->name, $prev->name),
                    role: $mergeText($cur->role, $prev->role),
                    url: $cur->url,
                    description: $mergeText($cur->description, $prev->description),
                    bullets: $mergeTexts($cur->bullets, $prev->bullets),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            customSections: $customSections,
        );
    }
}
