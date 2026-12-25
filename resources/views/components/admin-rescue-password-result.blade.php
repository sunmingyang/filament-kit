@php
    /** @var \Sunmingyang\FilamentKit\AdminRescue\PasswordResetResult $result */
    $password = $result->plainPassword;
    $accountLine = $result->targetEmail !== null
        ? $result->targetEmail.' / '.$password
        : $result->targetLabel.' / '.$password;

    $copiedLabel = __('filament-kit::kit.admin_rescue.reset_password.copied');
    $copyPasswordLabel = __('filament-kit::kit.admin_rescue.reset_password.copy_password');
    $copyAccountLabel = __('filament-kit::kit.admin_rescue.reset_password.copy_account');
@endphp

<div
    class="space-y-4"
    x-data="{
        copied: null,
        copyFailed: false,
        markCopied(target) {
            this.copyFailed = false;
            this.copied = target;
            window.setTimeout(() => { this.copied = null }, 2000);
        },
        markCopyFailed() {
            this.copied = null;
            this.copyFailed = true;
            window.setTimeout(() => { this.copyFailed = false }, 4000);
        },
        fallbackCopy(text) {
            const textarea = document.createElement('textarea');
            textarea.value = text;
            textarea.setAttribute('readonly', 'readonly');
            textarea.style.position = 'fixed';
            textarea.style.top = '-1000px';
            textarea.style.opacity = '0';
            document.body.appendChild(textarea);
            textarea.select();

            let copied = false;

            try {
                copied = document.execCommand('copy') === true;
            } catch (error) {
                copied = false;
            }

            document.body.removeChild(textarea);

            return copied;
        },
        copy(text, target) {
            if (navigator.clipboard !== undefined && window.isSecureContext === true) {
                navigator.clipboard.writeText(text)
                    .then(() => this.markCopied(target))
                    .catch(() => {
                        if (this.fallbackCopy(text) === true) {
                            this.markCopied(target);
                            return;
                        }
                        this.markCopyFailed();
                    });

                return;
            }

            if (this.fallbackCopy(text) === true) {
                this.markCopied(target);
                return;
            }

            this.markCopyFailed();
        },
    }"
>
    <div class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2">
        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-white/10 dark:bg-white/5">
            <div class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('filament-kit::kit.admin_rescue.reset_password.target_name') }}
            </div>
            <div class="mt-1 text-sm font-medium text-gray-950 dark:text-white">
                {{ $result->targetLabel }}
            </div>
        </div>

        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-white/10 dark:bg-white/5">
            <div class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('filament-kit::kit.admin_rescue.reset_password.target_email') }}
            </div>
            <div class="mt-1 text-sm font-medium text-gray-950 dark:text-white">
                {{ $result->targetEmail ?? '—' }}
            </div>
        </div>
    </div>

    <div>
        <div class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('filament-kit::kit.admin_rescue.reset_password.generated_password_label') }}
        </div>
        <div class="mt-1 select-all rounded-lg bg-gray-50 px-3 py-2.5 font-mono text-lg font-semibold tracking-wider text-gray-950 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-white dark:ring-white/10">
            {{ $password }}
        </div>
    </div>

    <p class="text-sm font-medium text-danger-600 dark:text-danger-400">
        {{ __('filament-kit::kit.admin_rescue.reset_password.one_time_notice') }}
    </p>

    <p class="text-xs text-gray-500 dark:text-gray-400">
        {{ __('filament-kit::kit.admin_rescue.reset_password.reset_at') }}：{{ $result->resetAt->format('Y-m-d H:i:s') }}
    </p>

    <div class="flex flex-wrap gap-2">
        <x-filament::button
            type="button"
            color="gray"
            icon="heroicon-o-clipboard"
            data-copy="{{ $password }}"
            x-on:click="copy($el.dataset.copy, 'password')"
        >
            <span
                x-text="copied === 'password' ? $el.dataset.copiedLabel : $el.dataset.label"
                data-label="{{ $copyPasswordLabel }}"
                data-copied-label="{{ $copiedLabel }}"
            ></span>
        </x-filament::button>

        <x-filament::button
            type="button"
            color="primary"
            icon="heroicon-o-document-duplicate"
            data-copy="{{ $accountLine }}"
            x-on:click="copy($el.dataset.copy, 'account')"
        >
            <span
                x-text="copied === 'account' ? $el.dataset.copiedLabel : $el.dataset.label"
                data-label="{{ $copyAccountLabel }}"
                data-copied-label="{{ $copiedLabel }}"
            ></span>
        </x-filament::button>
    </div>

    <p
        class="text-sm font-medium text-danger-600 dark:text-danger-400"
        style="display: none"
        x-show="copyFailed"
    >
        {{ __('filament-kit::kit.admin_rescue.reset_password.copy_failed') }}
    </p>
</div>
