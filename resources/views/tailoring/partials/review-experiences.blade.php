            <!-- 3. Tailored Work Experiences -->
            <div class="sheet p-6 sm:p-8 space-y-6">
                <h2 class="text-base font-semibold text-ink flex items-center gap-2 border-b border-line pb-3">
                    {{ $experienceFirst ? 2 : 3 }}. Pengalaman Kerja (Tailored Bullets)
                </h2>

                <div class="divide-y divide-line">
                    @foreach ($tailoredData['experiences'] ?? [] as $expIndex => $exp)
                        <div class="py-6 first:pt-0 last:pb-0 space-y-4">
                            <!-- Hidden Source ID -->
                            <input type="hidden" name="experiences[{{ $expIndex }}][source_id]" value="{{ $exp['source_id'] }}">

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label for="experiences[{{ $expIndex }}][position]" class="block text-sm font-medium text-ink-3 mb-1">Posisi / Jabatan</label>
                                    <input type="text" id="experiences[{{ $expIndex }}][position]" name="experiences[{{ $expIndex }}][position]" value="{{ $exp['position'] }}" required
                                           class="w-full">
                                </div>
                                <div>
                                    <label for="experiences[{{ $expIndex }}][company]" class="block text-sm font-medium text-ink-3 mb-1">Nama Perusahaan</label>
                                    <input type="text" id="experiences[{{ $expIndex }}][company]" name="experiences[{{ $expIndex }}][company]" value="{{ $exp['company'] }}" required
                                           class="w-full">
                                </div>
                                <div>
                                    <label for="experiences[{{ $expIndex }}][start_date]" class="block text-sm font-medium text-ink-3 mb-1">Tanggal Mulai</label>
                                    <input type="text" id="experiences[{{ $expIndex }}][start_date]" name="experiences[{{ $expIndex }}][start_date]" value="{{ $exp['start_date'] }}" required
                                           class="w-full">
                                </div>
                                <div>
                                    <label for="experiences[{{ $expIndex }}][end_date]" class="block text-sm font-medium text-ink-3 mb-1">Tanggal Selesai (Kosongkan jika aktif)</label>
                                    <input type="text" id="experiences[{{ $expIndex }}][end_date]" name="experiences[{{ $expIndex }}][end_date]" value="{{ $exp['end_date'] ?? '' }}"
                                           class="w-full">
                                </div>
                            </div>

                            <!-- Bullet Points -->
                            <div class="space-y-3 pt-2">
                                <label class="block text-sm font-semibold text-ink-2">Poin Pencapaian Reframed</label>
                                @foreach ($exp['bullet_points'] ?? [] as $bIndex => $b)
                                    <div class="space-y-1">
                                        <input type="hidden" name="experiences[{{ $expIndex }}][bullet_points][{{ $bIndex }}][source_bullet_id]" value="{{ is_array($b) ? $b['source_bullet_id'] : '' }}">
                                        <textarea aria-label="Poin" name="experiences[{{ $expIndex }}][bullet_points][{{ $bIndex }}][content]" rows="2" required
                                                  class="w-full">{{ is_array($b) ? ($b['content'] ?? '') : $b }}</textarea>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
