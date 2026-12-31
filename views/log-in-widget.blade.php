<div class="form-group cf-turnstile"
     data-sitekey="{{ $settings->get('flectar-turnstile.site_key') }}"
     data-response-field-name="turnstileToken"
     data-theme="light"
     data-size="flexible"></div>
<script>
    // Since Flarum 2.1 this page follows the forum's color scheme.
    if (getComputedStyle(document.documentElement).colorScheme === 'dark') {
        document.currentScript.previousElementSibling.dataset.theme = 'dark';
    }
</script>
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
