@extends('layouts.app')

@section('content')
<div class="max-w-4xl mx-auto space-y-8">
    <div>
        <h1 class="text-2xl sm:text-3xl font-medium mb-2">Review Hasil Parsing CV</h1>
        <p class="text-sm text-ink-3">Berikut adalah data yang berhasil diekstrak oleh AI. Silakan periksa, edit jika ada kesalahan, lalu simpan ke Master Profile Anda.</p>
    </div>

    <form action="{{ route('cv.review.save') }}" method="POST" class="space-y-8">
        @csrf

        <!-- 1. PERSONAL DETAILS -->
        <div class="sheet p-6 space-y-6">
            <h2 class="text-lg font-semibold text-ink border-b border-line pb-2">1. Detail Pribadi</h2>
            
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                <div>
                    <label for="profile[name]" class="block text-sm font-medium text-ink-2">Nama Lengkap</label>
                    <input type="text" id="profile[name]" name="profile[name]" value="{{ old('profile.name', $parsedCv['profile']['name'] ?? '') }}" required
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="profile[email]" class="block text-sm font-medium text-ink-2">Alamat Email</label>
                    <input type="email" id="profile[email]" name="profile[email]" value="{{ old('profile.email', $parsedCv['profile']['email'] ?? '') }}" required
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="profile[phone]" class="block text-sm font-medium text-ink-2">Nomor Telepon</label>
                    <input type="text" id="profile[phone]" name="profile[phone]" value="{{ old('profile.phone', $parsedCv['profile']['phone'] ?? '') }}"
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="profile[location]" class="block text-sm font-medium text-ink-2">Lokasi (Kota, Negara)</label>
                    <input type="text" id="profile[location]" name="profile[location]" value="{{ old('profile.location', $parsedCv['profile']['location'] ?? '') }}"
                           class="mt-1 block w-full">
                </div>
            </div>

            <div>
                <label for="profile[summary]" class="block text-sm font-medium text-ink-2">Ringkasan Profesional</label>
                <textarea id="profile[summary]" name="profile[summary]" rows="4"
                          class="mt-1 block w-full">{{ old('profile.summary', $parsedCv['profile']['summary'] ?? '') }}</textarea>
            </div>

            <!-- Social Links -->
            <div>
                <label class="block text-sm font-medium text-ink-2 mb-2">Tautan Sosial & Portfolio</label>
                <div id="profile-links-container" class="space-y-2">
                    @php
                        $links = old('profile.links', $parsedCv['profile']['links'] ?? []);
                    @endphp
                    @foreach ($links as $index => $link)
                        <div class="flex gap-2">
                            <input type="url" name="profile[links][]" aria-label="Tautan" value="{{ $link }}" placeholder="https://..."
                                   class="flex-1">
                            <button type="button" onclick="this.parentNode.remove()"
                                    class="btn btn-danger">Remove</button>
                        </div>
                    @endforeach
                </div>
                <button type="button" id="add-link-btn"
                        class="btn btn-sm mt-2">
                    + Tambah Tautan
                </button>
            </div>
        </div>

        <!-- 2. WORK EXPERIENCE -->
        <div class="sheet p-6 space-y-6">
            <div class="flex flex-wrap justify-between items-center gap-2 border-b border-line pb-2">
                <h2 class="text-lg font-semibold text-ink">2. Pengalaman Kerja</h2>
                <button type="button" id="add-exp-btn"
                        class="btn btn-sm">
                    + Tambah Pengalaman
                </button>
            </div>

            <div id="experiences-container" class="space-y-6 divide-y divide-line">
                @php
                    $experiences = old('experiences', $parsedCv['experiences'] ?? []);
                @endphp
                @foreach ($experiences as $expIndex => $exp)
                    <div class="experience-card pt-6 first:pt-0 space-y-4" data-index="{{ $expIndex }}">
                        <div class="flex flex-wrap justify-between items-start gap-3">
                            <h3 class="text-sm font-semibold text-ink-3">Pengalaman #<span class="exp-num">{{ $expIndex + 1 }}</span></h3>
                            <button type="button" onclick="this.closest('.experience-card').remove(); renumberExperiences();"
                                    class="btn-quiet text-bad">Hapus Pengalaman</button>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="experiences[{{ $expIndex }}][company]" class="block text-sm font-medium text-ink-2">Nama Perusahaan</label>
                                <input type="text" id="experiences[{{ $expIndex }}][company]" name="experiences[{{ $expIndex }}][company]" value="{{ $exp['company'] ?? '' }}"
                                       class="mt-1 block w-full">
                            </div>
                            <div>
                                <label for="experiences[{{ $expIndex }}][position]" class="block text-sm font-medium text-ink-2">Jabatan / Posisi</label>
                                <input type="text" id="experiences[{{ $expIndex }}][position]" name="experiences[{{ $expIndex }}][position]" value="{{ $exp['position'] ?? '' }}"
                                       class="mt-1 block w-full">
                            </div>
                            <div>
                                <label for="experiences[{{ $expIndex }}][start_date]" class="block text-sm font-medium text-ink-2">Tanggal Mulai</label>
                                <input type="month" id="experiences[{{ $expIndex }}][start_date]" name="experiences[{{ $expIndex }}][start_date]" value="{{ isset($exp['start_date']) ? substr($exp['start_date'], 0, 7) : '' }}"
                                       class="mt-1 block w-full">
                            </div>
                            <div>
                                <label for="experiences[{{ $expIndex }}][end_date]" class="block text-sm font-medium text-ink-2">Tanggal Selesai (Kosongkan jika aktif saat ini)</label>
                                <input type="month" id="experiences[{{ $expIndex }}][end_date]" name="experiences[{{ $expIndex }}][end_date]" value="{{ isset($exp['end_date']) ? substr($exp['end_date'], 0, 7) : '' }}"
                                       class="mt-1 block w-full">
                            </div>
                        </div>

                        <!-- Bullets -->
                        <div>
                            <label class="block text-sm font-medium text-ink-2 mb-1">Poin Pencapaian & Tanggung Jawab</label>
                            <div class="bullets-container space-y-2" id="exp-bullets-{{ $expIndex }}">
                                @php
                                    $bullets = $exp['bullet_points'] ?? [];
                                @endphp
                                @foreach ($bullets as $bIndex => $bullet)
                                    <div class="flex gap-2 items-start">
                                        <textarea name="experiences[{{ $expIndex }}][bullets][{{ $bIndex }}][content]" rows="1" aria-label="Poin"
                                                  class="flex-1">{{ $bullet }}</textarea>
                                        <button type="button" onclick="this.parentNode.remove()"
                                                class="btn btn-danger">Remove</button>
                                    </div>
                                @endforeach
                            </div>
                            <button type="button" onclick="addExpBullet({{ $expIndex }})"
                                    class="btn btn-sm mt-2">
                                + Tambah Poin
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <!-- 3. PROJECTS -->
        <div class="sheet p-6 space-y-6">
            <div class="flex flex-wrap justify-between items-center gap-2 border-b border-line pb-2">
                <h2 class="text-lg font-semibold text-ink">3. Project Portfolio</h2>
                <button type="button" id="add-proj-btn"
                        class="btn btn-sm">
                    + Tambah Project
                </button>
            </div>

            <div id="projects-container" class="space-y-6 divide-y divide-line">
                @php
                    $projects = old('projects', $parsedCv['projects'] ?? []);
                @endphp
                @foreach ($projects as $projIndex => $proj)
                    <div class="project-card pt-6 first:pt-0 space-y-4" data-index="{{ $projIndex }}">
                        <div class="flex flex-wrap justify-between items-start gap-3">
                            <h3 class="text-sm font-semibold text-ink-3">Project #<span class="proj-num">{{ $projIndex + 1 }}</span></h3>
                            <button type="button" onclick="this.closest('.project-card').remove(); renumberProjects();"
                                    class="btn-quiet text-bad">Hapus Project</button>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div class="sm:col-span-2">
                                <label for="projects[{{ $projIndex }}][name]" class="block text-sm font-medium text-ink-2">Nama Project</label>
                                <input type="text" id="projects[{{ $projIndex }}][name]" name="projects[{{ $projIndex }}][name]" value="{{ $proj['name'] ?? '' }}"
                                       class="mt-1 block w-full">
                            </div>
                            <div>
                                <label for="projects[{{ $projIndex }}][link]" class="block text-sm font-medium text-ink-2">Link Project (Optional)</label>
                                <input type="url" id="projects[{{ $projIndex }}][link]" name="projects[{{ $projIndex }}][link]" value="{{ $proj['link'] ?? '' }}"
                                       class="mt-1 block w-full">
                            </div>
                        </div>

                        <div>
                            <label for="projects[{{ $projIndex }}][tech_stack]" class="block text-sm font-medium text-ink-2">Tech Stack (pisahkan dengan koma)</label>
                            <input type="text" id="projects[{{ $projIndex }}][tech_stack]" name="projects[{{ $projIndex }}][tech_stack]"
                                   value="{{ is_array($proj['tech_stack'] ?? null) ? implode(', ', $proj['tech_stack']) : ($proj['tech_stack'] ?? '') }}"
                                   class="mt-1 block w-full"
                                   placeholder="Laravel, React, Tailwind CSS">
                        </div>

                        <!-- Bullets -->
                        <div>
                            <label class="block text-sm font-medium text-ink-2 mb-1">Deskripsi & Pencapaian Project</label>
                            <div class="bullets-container space-y-2" id="proj-bullets-{{ $projIndex }}">
                                @php
                                    $bullets = $proj['bullet_points'] ?? [];
                                @endphp
                                @foreach ($bullets as $bIndex => $bullet)
                                    <div class="flex gap-2 items-start">
                                        <textarea name="projects[{{ $projIndex }}][bullets][{{ $bIndex }}][content]" rows="1" aria-label="Poin"
                                                  class="flex-1">{{ $bullet }}</textarea>
                                        <button type="button" onclick="this.parentNode.remove()"
                                                class="btn btn-danger">Remove</button>
                                    </div>
                                @endforeach
                            </div>
                            <button type="button" onclick="addProjBullet({{ $projIndex }})"
                                    class="btn btn-sm mt-2">
                                + Tambah Poin
                            </button>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <!-- 4. EDUCATION -->
        <div class="sheet p-6 space-y-6">
            <div class="flex flex-wrap justify-between items-center gap-2 border-b border-line pb-2">
                <h2 class="text-lg font-semibold text-ink">4. Pendidikan</h2>
                <button type="button" id="add-edu-btn"
                        class="btn btn-sm">
                    + Tambah Pendidikan
                </button>
            </div>

            <div id="education-container" class="space-y-6 divide-y divide-line">
                @php
                    $education = old('education', $parsedCv['education'] ?? []);
                @endphp
                @foreach ($education as $eduIndex => $edu)
                    <div class="edu-card pt-6 first:pt-0 space-y-4" data-index="{{ $eduIndex }}">
                        <div class="flex flex-wrap justify-between items-start gap-3">
                            <h3 class="text-sm font-semibold text-ink-3">Pendidikan #<span class="edu-num">{{ $eduIndex + 1 }}</span></h3>
                            <button type="button" onclick="this.closest('.edu-card').remove(); renumberEducation();"
                                    class="btn-quiet text-bad">Hapus Pendidikan</button>
                        </div>

                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="education[{{ $eduIndex }}][institution]" class="block text-sm font-medium text-ink-2">Nama Institusi</label>
                                <input type="text" id="education[{{ $eduIndex }}][institution]" name="education[{{ $eduIndex }}][institution]" value="{{ $edu['institution'] ?? '' }}"
                                       class="mt-1 block w-full">
                            </div>
                            <div>
                                <label for="education[{{ $eduIndex }}][degree]" class="block text-sm font-medium text-ink-2">Gelar / Bidang Studi</label>
                                <input type="text" id="education[{{ $eduIndex }}][degree]" name="education[{{ $eduIndex }}][degree]" value="{{ $edu['degree'] ?? '' }}"
                                       class="mt-1 block w-full">
                            </div>
                            <div>
                                <label for="education[{{ $eduIndex }}][start_date]" class="block text-sm font-medium text-ink-2">Tanggal Mulai</label>
                                <input type="month" id="education[{{ $eduIndex }}][start_date]" name="education[{{ $eduIndex }}][start_date]" value="{{ isset($edu['start_date']) ? substr($edu['start_date'], 0, 7) : '' }}"
                                       class="mt-1 block w-full">
                            </div>
                            <div>
                                <label for="education[{{ $eduIndex }}][end_date]" class="block text-sm font-medium text-ink-2">Tanggal Lulus (atau estimasi)</label>
                                <input type="month" id="education[{{ $eduIndex }}][end_date]" name="education[{{ $eduIndex }}][end_date]" value="{{ isset($edu['end_date']) ? substr($edu['end_date'], 0, 7) : '' }}"
                                       class="mt-1 block w-full">
                            </div>
                        </div>

                        <div>
                            <label for="education[{{ $eduIndex }}][notes]" class="block text-sm font-medium text-ink-2">Catatan Lainnya (IPK, Penghargaan, dll.)</label>
                            <input type="text" id="education[{{ $eduIndex }}][notes]" name="education[{{ $eduIndex }}][notes]" value="{{ $edu['notes'] ?? '' }}"
                                   class="mt-1 block w-full">
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <!-- 5. SKILLS -->
        <div class="sheet p-6 space-y-6">
            <div class="flex flex-wrap justify-between items-center gap-2 border-b border-line pb-2">
                <h2 class="text-lg font-semibold text-ink">5. Skill / Keahlian</h2>
                <button type="button" id="add-skill-btn"
                        class="btn btn-sm">
                    + Tambah Skill
                </button>
            </div>

            <div id="skills-container" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @php
                    $skills = old('skills', $parsedCv['skills'] ?? []);
                @endphp
                @foreach ($skills as $skillIndex => $skill)
                    <div class="skill-card flex gap-2 items-center" data-index="{{ $skillIndex }}">
                        <input type="text" name="skills[{{ $skillIndex }}][name]" value="{{ $skill['name'] ?? '' }}" placeholder="Nama Skill" aria-label="Nama Skill" required
                               class="flex-1">
                        <input type="text" name="skills[{{ $skillIndex }}][category]" value="{{ $skill['category'] ?? '' }}" placeholder="Kategori" aria-label="Kategori" required
                               class="w-1/3">
                        <button type="button" onclick="this.closest('.skill-card').remove();"
                                class="btn-quiet text-bad" aria-label="Hapus">&times;</button>
                    </div>
                @endforeach
            </div>
        </div>

        <!-- 6. CERTIFICATIONS -->
        <div class="sheet p-6 space-y-6">
            <div class="flex flex-wrap justify-between items-center gap-2 border-b border-line pb-2">
                <h2 class="text-lg font-semibold text-ink">6. Sertifikasi</h2>
                <button type="button" id="add-cert-btn"
                        class="btn btn-sm">
                    + Tambah Sertifikasi
                </button>
            </div>

            <div id="certifications-container" class="space-y-4">
                @php
                    $certifications = old('certifications', $parsedCv['certifications'] ?? []);
                @endphp
                @foreach ($certifications as $certIndex => $cert)
                    <div class="cert-card flex gap-4 items-center" data-index="{{ $certIndex }}">
                        <div class="flex-1 grid grid-cols-1 md:grid-cols-3 gap-2">
                            <input type="text" name="certifications[{{ $certIndex }}][name]" value="{{ $cert['name'] ?? '' }}" placeholder="Nama Sertifikat" aria-label="Nama Sertifikat" required
                                  >
                            <input type="text" name="certifications[{{ $certIndex }}][issuer]" value="{{ $cert['issuer'] ?? '' }}" placeholder="Penerbit" aria-label="Penerbit" required
                                  >
                            <input type="text" name="certifications[{{ $certIndex }}][year]" value="{{ $cert['year'] ?? '' }}" placeholder="Tahun" aria-label="Tahun" required maxlength="4" pattern="\d{4}">
                        </div>
                        <button type="button" onclick="this.closest('.cert-card').remove();"
                                class="btn-quiet text-bad" aria-label="Hapus">&times;</button>
                    </div>
                @endforeach
            </div>
        </div>

        <!-- Konfirmasi Master Profile Merge/Overwrite Warning -->
        <div class="notice notice-warn">
            <p class="font-medium">Konfirmasi Penyimpanan Data:</p>
            <p>
                Data pengalaman kerja, pendidikan, project, sertifikasi, dan skill baru dari CV ini akan <strong>ditambahkan (merge)</strong> ke dalam Master Profile Anda saat ini. Data detail pribadi (nama, email, telepon, lokasi, summary) akan <strong>diperbarui/ditimpa (overwrite)</strong> dengan data di bawah ini.
            </p>
        </div>

        <!-- Buttons -->
        <div class="flex justify-end gap-3 pt-2">
            <a href="{{ route('cv.upload.form') }}"
               class="btn">
                Ulangi Upload
            </a>
            <button type="submit"
                    class="btn btn-primary">
                Simpan ke Master Profile
            </button>
        </div>
    </form>
</div>

<script>
    // 1. Social Links dynamic addition
    document.getElementById('add-link-btn').addEventListener('click', function() {
        const container = document.getElementById('profile-links-container');
        const div = document.createElement('div');
        div.className = 'flex gap-2';
        div.innerHTML = `
            <input type="url" name="profile[links][]" aria-label="Tautan" placeholder="https://..."
                   class="flex-1">
            <button type="button" onclick="this.parentNode.remove()"
                    class="btn btn-danger">Remove</button>
        `;
        container.appendChild(div);
    });

    // 2. Work Experiences dynamic handlers
    let expCount = {{ count($experiences) }};
    document.getElementById('add-exp-btn').addEventListener('click', function() {
        const container = document.getElementById('experiences-container');
        const div = document.createElement('div');
        div.className = 'experience-card pt-6 space-y-4';
        div.setAttribute('data-index', expCount);
        div.innerHTML = `
            <div class="flex flex-wrap justify-between items-start gap-3">
                <h3 class="text-sm font-semibold text-ink-3">Pengalaman #<span class="exp-num">${expCount + 1}</span></h3>
                <button type="button" onclick="this.closest('.experience-card').remove(); renumberExperiences();"
                        class="btn-quiet text-bad">Hapus Pengalaman</button>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label for="experiences[${expCount}][company]" class="block text-sm font-medium text-ink-2">Nama Perusahaan</label>
                    <input type="text" id="experiences[${expCount}][company]" name="experiences[${expCount}][company]" required
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="experiences[${expCount}][position]" class="block text-sm font-medium text-ink-2">Jabatan / Posisi</label>
                    <input type="text" id="experiences[${expCount}][position]" name="experiences[${expCount}][position]" required
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="experiences[${expCount}][start_date]" class="block text-sm font-medium text-ink-2">Tanggal Mulai</label>
                    <input type="month" id="experiences[${expCount}][start_date]" name="experiences[${expCount}][start_date]" required
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="experiences[${expCount}][end_date]" class="block text-sm font-medium text-ink-2">Tanggal Selesai (Kosongkan jika aktif saat ini)</label>
                    <input type="month" id="experiences[${expCount}][end_date]" name="experiences[${expCount}][end_date]"
                           class="mt-1 block w-full">
                </div>
            </div>
            <div>
                <label class="block text-sm font-medium text-ink-2 mb-1">Poin Pencapaian & Tanggung Jawab</label>
                <div class="bullets-container space-y-2" id="exp-bullets-${expCount}">
                    <div class="flex gap-2 items-start">
                        <textarea name="experiences[${expCount}][bullets][0][content]" rows="1" aria-label="Poin" required
                                  class="flex-1"></textarea>
                        <button type="button" onclick="this.parentNode.remove()"
                                class="btn btn-danger">Remove</button>
                    </div>
                </div>
                <button type="button" onclick="addExpBullet(${expCount})"
                        class="btn btn-sm mt-2">
                    + Tambah Poin
                </button>
            </div>
        `;
        container.appendChild(div);
        expCount++;
    });

    function addExpBullet(expIndex) {
        const container = document.getElementById(`exp-bullets-${expIndex}`);
        const count = container.children.length;
        const div = document.createElement('div');
        div.className = 'flex gap-2 items-start';
        div.innerHTML = `
            <textarea name="experiences[${expIndex}][bullets][${count}][content]" rows="1" aria-label="Poin" required
                      class="flex-1"></textarea>
            <button type="button" onclick="this.parentNode.remove()"
                    class="btn btn-danger">Remove</button>
        `;
        container.appendChild(div);
    }

    function renumberExperiences() {
        const cards = document.querySelectorAll('#experiences-container .experience-card');
        cards.forEach((card, index) => {
            card.querySelector('.exp-num').textContent = index + 1;
        });
    }

    // 3. Projects dynamic handlers
    let projCount = {{ count($projects) }};
    document.getElementById('add-proj-btn').addEventListener('click', function() {
        const container = document.getElementById('projects-container');
        const div = document.createElement('div');
        div.className = 'project-card pt-6 space-y-4';
        div.setAttribute('data-index', projCount);
        div.innerHTML = `
            <div class="flex flex-wrap justify-between items-start gap-3">
                <h3 class="text-sm font-semibold text-ink-3">Project #<span class="proj-num">${projCount + 1}</span></h3>
                <button type="button" onclick="this.closest('.project-card').remove(); renumberProjects();"
                        class="btn-quiet text-bad">Hapus Project</button>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div class="sm:col-span-2">
                    <label for="projects[${projCount}][name]" class="block text-sm font-medium text-ink-2">Nama Project</label>
                    <input type="text" id="projects[${projCount}][name]" name="projects[${projCount}][name]" required
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="projects[${projCount}][link]" class="block text-sm font-medium text-ink-2">Link Project (Optional)</label>
                    <input type="url" id="projects[${projCount}][link]" name="projects[${projCount}][link]"
                           class="mt-1 block w-full">
                </div>
            </div>
            <div>
                <label for="projects[${projCount}][tech_stack]" class="block text-sm font-medium text-ink-2">Tech Stack (pisahkan dengan koma)</label>
                <input type="text" id="projects[${projCount}][tech_stack]" name="projects[${projCount}][tech_stack]"
                       class="mt-1 block w-full"
                       placeholder="Laravel, React, Tailwind CSS">
            </div>
            <div>
                <label class="block text-sm font-medium text-ink-2 mb-1">Deskripsi & Pencapaian Project</label>
                <div class="bullets-container space-y-2" id="proj-bullets-${projCount}">
                    <div class="flex gap-2 items-start">
                        <textarea name="projects[${projCount}][bullets][0][content]" rows="1" aria-label="Poin" required
                                  class="flex-1"></textarea>
                        <button type="button" onclick="this.parentNode.remove()"
                                class="btn btn-danger">Remove</button>
                    </div>
                </div>
                <button type="button" onclick="addProjBullet(${projCount})"
                        class="btn btn-sm mt-2">
                    + Tambah Poin
                </button>
            </div>
        `;
        container.appendChild(div);
        projCount++;
    });

    function addProjBullet(projIndex) {
        const container = document.getElementById(`proj-bullets-${projIndex}`);
        const count = container.children.length;
        const div = document.createElement('div');
        div.className = 'flex gap-2 items-start';
        div.innerHTML = `
            <textarea name="projects[${projIndex}][bullets][${count}][content]" rows="1" aria-label="Poin" required
                      class="flex-1"></textarea>
            <button type="button" onclick="this.parentNode.remove()"
                    class="btn btn-danger">Remove</button>
        `;
        container.appendChild(div);
    }

    function renumberProjects() {
        const cards = document.querySelectorAll('#projects-container .project-card');
        cards.forEach((card, index) => {
            card.querySelector('.proj-num').textContent = index + 1;
        });
    }

    // 4. Education dynamic handlers
    let eduCount = {{ count($education) }};
    document.getElementById('add-edu-btn').addEventListener('click', function() {
        const container = document.getElementById('education-container');
        const div = document.createElement('div');
        div.className = 'edu-card pt-6 space-y-4';
        div.innerHTML = `
            <div class="flex flex-wrap justify-between items-start gap-3">
                <h3 class="text-sm font-semibold text-ink-3">Pendidikan #<span class="edu-num">${eduCount + 1}</span></h3>
                <button type="button" onclick="this.closest('.edu-card').remove(); renumberEducation();"
                        class="btn-quiet text-bad">Hapus Pendidikan</button>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label for="education[${eduCount}][institution]" class="block text-sm font-medium text-ink-2">Nama Institusi</label>
                    <input type="text" id="education[${eduCount}][institution]" name="education[${eduCount}][institution]" required
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="education[${eduCount}][degree]" class="block text-sm font-medium text-ink-2">Gelar / Bidang Studi</label>
                    <input type="text" id="education[${eduCount}][degree]" name="education[${eduCount}][degree]" required
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="education[${eduCount}][start_date]" class="block text-sm font-medium text-ink-2">Tanggal Mulai</label>
                    <input type="month" id="education[${eduCount}][start_date]" name="education[${eduCount}][start_date]" required
                           class="mt-1 block w-full">
                </div>
                <div>
                    <label for="education[${eduCount}][end_date]" class="block text-sm font-medium text-ink-2">Tanggal Lulus (atau estimasi)</label>
                    <input type="month" id="education[${eduCount}][end_date]" name="education[${eduCount}][end_date]"
                           class="mt-1 block w-full">
                </div>
            </div>
            <div>
                <label for="education[${eduCount}][notes]" class="block text-sm font-medium text-ink-2">Catatan Lainnya (IPK, Penghargaan, dll.)</label>
                <input type="text" id="education[${eduCount}][notes]" name="education[${eduCount}][notes]"
                       class="mt-1 block w-full">
            </div>
        `;
        container.appendChild(div);
        eduCount++;
    });

    function renumberEducation() {
        const cards = document.querySelectorAll('#education-container .edu-card');
        cards.forEach((card, index) => {
            card.querySelector('.edu-num').textContent = index + 1;
        });
    }

    // 5. Skills dynamic handlers
    let skillCount = {{ count($skills) }};
    document.getElementById('add-skill-btn').addEventListener('click', function() {
        const container = document.getElementById('skills-container');
        const div = document.createElement('div');
        div.className = 'skill-card flex gap-2 items-center';
        div.setAttribute('data-index', skillCount);
        div.innerHTML = `
            <input type="text" name="skills[${skillCount}][name]" placeholder="Nama Skill" aria-label="Nama Skill" required
                   class="flex-1">
            <input type="text" name="skills[${skillCount}][category]" placeholder="Kategori" aria-label="Kategori" required
                   class="w-1/3">
            <button type="button" onclick="this.closest('.skill-card').remove();"
                    class="btn-quiet text-bad" aria-label="Hapus">&times;</button>
        `;
        container.appendChild(div);
        skillCount++;
    });

    // 6. Certifications dynamic handlers
    let certCount = {{ count($certifications) }};
    document.getElementById('add-cert-btn').addEventListener('click', function() {
        const container = document.getElementById('certifications-container');
        const div = document.createElement('div');
        div.className = 'cert-card flex gap-4 items-center';
        div.setAttribute('data-index', certCount);
        div.innerHTML = `
            <div class="flex-1 grid grid-cols-1 md:grid-cols-3 gap-2">
                <input type="text" name="certifications[${certCount}][name]" placeholder="Nama Sertifikat" aria-label="Nama Sertifikat" required
                      >
                <input type="text" name="certifications[${certCount}][issuer]" placeholder="Penerbit" aria-label="Penerbit" required
                      >
                <input type="text" name="certifications[${certCount}][year]" placeholder="Tahun" aria-label="Tahun" required maxlength="4" pattern="\\d{4}">
            </div>
            <button type="button" onclick="this.closest('.cert-card').remove();"
                    class="btn-quiet text-bad" aria-label="Hapus">&times;</button>
        `;
        container.appendChild(div);
        certCount++;
    });
</script>
@endsection
