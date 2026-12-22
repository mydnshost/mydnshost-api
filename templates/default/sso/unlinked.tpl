{% autoescape false %}
{% block subject %}
Your {{ sitename }} account is no longer linked to {{ provider }}.
{% endblock %}

{% block body %}
Hi {{ user.getRealName() }},

This email is to let you know that your account on {{ sitename }} is no longer linked to {{ provider }}, so you can no longer use it to log in.

{% if localLogin and canReset %}
You will need to set a new password instead, and will get another email with instructions for doing so. If you have missed it, you can ask for another one from the login page. Any 2FA keys or passkeys that you had before your account was linked can be used again.
{% elseif localLogin %}
You will be given a new password to log in with instead. Any 2FA keys or passkeys that you had before your account was linked can be used again.
{% endif %}

{% include 'footer.txt' %}
{% endblock %}
{% endautoescape %}
