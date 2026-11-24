            <!-- 3. Tailored Work Experiences -->
            <div class="glass-panel p-6 sm:p-8 rounded-3xl border border-slate-800 space-y-6">
                <h3 class="text-base font-bold text-white flex items-center gap-2 border-b border-slate-800 pb-3">
                    <svg class="w-5 h-5 text-purple-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2 2v2m4 6h.01M5 20h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                    </svg>
                    {{ $experienceFirst ? 2 : 3 }}. Pengalaman Kerja (Tailored Bullets)
                </h3>

                <div class="space-y-6">
                    @foreach ($tailoredData['experiences'] ?? [] as $expIndex => $exp)
                        <div class="p-5 rounded-2xl bg-slate-950/60 border border-slate-800/80 space-y-4">
                            <!-- Hidden Source ID -->
                            <input type="hidden" name="experiences[{{ $expIndex }}][source_id]" value="{{ $exp['source_id'] }}">

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-xs font-medium text-slate-400 mb-1">Posisi / Jabatan</label>
                                    <input type="text" name="experiences[{{ $expIndex }}][position]" value="{{ $exp['position'] }}" required
                                           class="w-full text-xs bg-slate-900 border border-slate-700/80 rounded-xl p-2.5 text-white">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-400 mb-1">Nama Perusahaan</label>
                                    <input type="text" name="experiences[{{ $expIndex }}][company]" value="{{ $exp['company'] }}" required
                                           class="w-full text-xs bg-slate-900 border border-slate-700/80 rounded-xl p-2.5 text-white">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-400 mb-1">Tanggal Mulai</label>
                                    <input type="text" name="experiences[{{ $expIndex }}][start_date]" value="{{ $exp['start_date'] }}" required
                                           class="w-full text-xs bg-slate-900 border border-slate-700/80 rounded-xl p-2.5 text-white">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-400 mb-1">Tanggal Selesai (Kosongkan jika aktif)</label>
                                    <input type="text" name="experiences[{{ $expIndex }}][end_date]" value="{{ $exp['end_date'] ?? '' }}"
                                           class="w-full text-xs bg-slate-900 border border-slate-700/80 rounded-xl p-2.5 text-white">
                                </div>
                            </div>

                            <!-- Bullet Points -->
                            <div class="space-y-3 pt-2">
                                <label class="block text-xs font-bold text-slate-300">Poin Pencapaian Reframed</label>
                                @foreach ($exp['bullet_points'] ?? [] as $bIndex => $b)
                                    <div class="space-y-1">
                                        <input type="hidden" name="experiences[{{ $expIndex }}][bullet_points][{{ $bIndex }}][source_bullet_id]" value="{{ is_array($b) ? $b['source_bullet_id'] : '' }}">
                                        <textarea name="experiences[{{ $expIndex }}][bullet_points][{{ $bIndex }}][content]" rows="2" required
                                                  class="w-full p-2.5 text-xs bg-slate-900 border border-slate-700/80 rounded-xl text-slate-200">{{ is_array($b) ? ($b['content'] ?? '') : $b }}</textarea>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
