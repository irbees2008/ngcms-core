{% if sso_login_url %}
<div class="text-center"><a href="{{ sso_login_url|e('html_attr') }}">{{ lang['sso_login']|e }}</a></div>
{% endif %}
