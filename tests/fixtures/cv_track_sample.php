<?php
// Shared sample for CV section-order tests (also used to build the pre-change PDF snapshot).
return [
    'summary' => 'Lulusan D3 Manajemen Informatika dengan pengalaman verifikasi data.',
    'experiences' => [[
        'source_id' => '1', 'position' => 'Staf Operasional Gudang', 'company' => 'PT Contoh Logistik',
        'start_date' => '2025-01-01', 'end_date' => '2025-12-01',
        'bullet_points' => [['source_bullet_id' => '2', 'content' => 'Melaporkan status muat secara real-time.']],
    ]],
    'education' => [[
        'source_id' => '1', 'institution' => 'Politeknik Negeri Contoh', 'degree' => 'D3 Manajemen Informatika',
        'start_date' => '2021-09-01', 'end_date' => '2024-09-01', 'notes' => 'IPK 3.50 / 4.00',
    ]],
    'skills_highlighted' => [['category' => 'Tools', 'skills' => ['MySQL', 'Excel']]],
    'projects' => [[
        'source_id' => '2', 'name' => 'SIPANTAU', 'tech_stack' => ['Laravel', 'MySQL'],
        'bullet_points' => [['source_bullet_id' => '5', 'content' => 'Membangun sistem monitoring aktivasi layanan.']],
    ]],
];
