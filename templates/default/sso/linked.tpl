{% autoescape false %}
{% block subject %}
Your {{ sitename }} account has been linked to {{ provider }}.
{% endblock %}

{% block body %}
Hi {{ user.getRealName() }},

This email is to let you know that your account on {{ sitename }} has been linked to {{ provider }}.

From now on you will need to use {{ provider }} to log in. Your old password, and any 2FA keys or passkeys that you had, can no longer be used. Any API keys that you have will keep working.

If you did not do this, please get in touch immediately.

{% include 'footer.txt' %}
{% endblock %}
{% endautoescape %}
