<?php

namespace App\Support;

/**
 * Ready-made folder trees a company can lay down in one step (connected template library, InfoDot #514). A template is a
 * list of folders, each with its own sub-folders; making it never moves, renames or deletes anything, and a folder that
 * already exists under the same name is used as it is (see FolderTree).
 */
final class FolderTemplates
{
    /** The connected template library standard (T1): the same keys, in this order, on every platform. */
    public const STANDARD = ['version', 'status', 'owner', 'reviewed_on', 'review_due_on', 'jurisdiction', 'qa_status', 'processes', 'stages', 'notice', 'sample_data'];

    public const JURISDICTIONS = ['ZA' => 'South Africa', 'any' => 'Any country'];

    public const STAGES = ['start', 'manage', 'grow'];

    /**
     * @var array<string, array{name: string, description: string, standard: array<string, mixed>, folders: list<array{name: string, about: string, children: list<string>}>}>
     */
    private const TEMPLATES = [
        'business-records' => [
            'name' => 'Business records',
            'description' => 'A place for every record a small South African business keeps: company papers, tax, money, customers, suppliers, staff and the way you work.',
            'standard' => [
                'version' => '1.0', 'status' => 'published', 'owner' => 'InfoDot library', 'reviewed_on' => '2026-12-13', 'review_due_on' => '2027-12-13',
                'jurisdiction' => 'ZA', 'qa_status' => 'tested', 'processes' => ['setting-up-business-records-and-a-filing-system'], 'stages' => ['start'],
                'notice' => 'A starting point, not legal advice.', 'sample_data' => false,
            ],
            'folders' => [
                ['name' => 'Company and legal', 'about' => 'Registration, licences and insurance', 'children' => ['Registration documents', 'Licences and permits', 'Insurance']],
                ['name' => 'Tax', 'about' => 'What you send to and receive from SARS', 'children' => ['Income tax', 'VAT', 'PAYE and UIF']],
                ['name' => 'Money', 'about' => 'Bank statements, invoices and receipts', 'children' => ['Bank statements', 'Invoices sent', 'Bills and receipts']],
                ['name' => 'Customers', 'about' => 'Quotes, orders and agreements with customers', 'children' => []],
                ['name' => 'Suppliers', 'about' => 'Orders and agreements with suppliers', 'children' => []],
                ['name' => 'Staff', 'about' => 'Contracts and job descriptions', 'children' => []],
                ['name' => 'Procedures and policies', 'about' => 'How the business works, written down', 'children' => []],
            ],
        ],
    ];

    /**
     * @return array{key: string, name: string, description: string, standard: array<string, mixed>, folders: list<array{name: string, about: string, children: list<string>}>, count: int}|null
     */
    public static function find(?string $key): ?array
    {
        $template = is_string($key) ? (self::TEMPLATES[$key] ?? null) : null;

        if ($template === null) {
            return null;
        }

        $count = count($template['folders']) + array_sum(array_map(fn (array $f) => count($f['children']), $template['folders']));

        return ['key' => $key] + $template + ['count' => $count];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::TEMPLATES);
    }
}
