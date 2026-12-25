<?php
$repoUrl = (string) (app_config('app.repo_url') ?: 'https://github.com/navneetyadav-code/WhatsGateway');
$authorName = (string) (app_config('app.author_name') ?: 'Navneet Kumar Yadav');
$supportEmail = (string) (app_config('app.support_email') ?: 'info.assistgroupofficial@gmail.com');
?>
    <!-- Left Promotional Panel (Hidden on mobile, 38% width on desktop) -->
    <div class="hidden lg:flex lg:w-[38%] bg-gradient-to-br from-brand-dark via-brand-wa_dark to-brand-wa_med p-10 flex-col justify-between relative overflow-hidden shadow-2xl z-10">
        <!-- Subtle Floating Abstract Background Elements -->
        <div class="absolute inset-0 pointer-events-none overflow-hidden">
            <svg class="absolute top-20 right-10 opacity-20 animate-float text-white w-32 h-32" viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
                <rect x="20" y="20" width="60" height="60" rx="16" stroke="currentColor" stroke-width="2"/>
                <circle cx="80" cy="80" r="6" fill="currentColor"/>
                <circle cx="20" cy="20" r="4" fill="currentColor"/>
                <path d="M20 50 H80" stroke="currentColor" stroke-width="1" stroke-dasharray="4 4"/>
            </svg>
            <svg class="absolute bottom-40 -left-10 opacity-10 animate-float-delayed text-brand-wa_light w-48 h-48" viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
                <path d="M50 10 C 25 10, 10 25, 10 50 C 10 75, 25 90, 50 90 C 75 90, 90 75, 90 50 C 90 25, 75 10, 50 10 Z" stroke="currentColor" stroke-width="2"/>
                <path d="M10 50 Q 50 20 90 50" stroke="currentColor" stroke-width="1" fill="transparent"/>
                <circle cx="50" cy="50" r="8" fill="currentColor"/>
            </svg>
        </div>

        <!-- Top Logo -->
        <div class="relative z-10 flex items-center gap-2.5">
            <img src="<?= e(base_url('assets/logo-bubble-click.svg')) ?>" alt="WhatsGateway Logo" class="w-8 h-8 rounded-lg object-contain shadow-sm border border-white/20">
            <span class="font-semibold text-white tracking-wide text-sm">WhatsGateway</span>
        </div>

        <!-- Middle Content -->
        <div class="relative z-10 my-auto py-4">
            <h1 class="text-3xl xl:text-4xl font-bold text-white leading-tight mb-3 xl:mb-4 tracking-tight">Your WhatsApp.<br>Your server.<br>Your rules.</h1>
            <p class="text-white/80 text-xs xl:text-sm leading-relaxed max-w-sm mb-6 xl:mb-8">
                Independent open-source WhatsApp automation gateway powered by Baileys. Self-hosted, lightweight, and customizable.
            </p>
            <ul class="space-y-3">
                <?php foreach (['Paced sending with limits you set', 'AI replies with your approval', 'Your data stays on your server'] as $featureText): ?>
                    <li class="flex items-center gap-3 text-sm font-medium text-white/90">
                        <div class="w-5 h-5 rounded-full bg-brand-wa_light/20 flex items-center justify-center text-brand-wa_light border border-brand-wa_light/30">
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"></path></svg>
                        </div>
                        <?= e($featureText) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

        <!-- Bottom Footer -->
        <div class="relative z-10 text-xs text-white/70 font-medium space-y-1">
            <div>Open source &bull; <a href="<?= e($repoUrl) ?>" target="_blank" rel="noopener noreferrer" class="text-white hover:underline font-semibold"><?= e($authorName) ?></a></div>
            <div class="text-meta text-white/60">Support / Inquiries: <a href="mailto:<?= e($supportEmail) ?>" class="text-white/80 hover:underline"><?= e($supportEmail) ?></a></div>
            <div class="text-meta text-white/40 pt-1">Independent open-source project. Not affiliated with or endorsed by Meta or WhatsApp Inc.</div>
        </div>
    </div>

