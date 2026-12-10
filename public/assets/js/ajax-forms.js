// Asistencia IA: agent-host-session://copilotcli/e81861a7-e5fc-4c0d-b3ab-468aa0c93678
document.querySelectorAll('form[method="post"]:not([data-no-ajax])').forEach((form) => {
    form.addEventListener('submit', async (event) => {
        // Evita duplicar el envío AJAX si otro manejador ya canceló el submit, por ejemplo, al confirmar una acción.
        if (event.defaultPrevented) {
            return;
        }
        event.preventDefault();

        const submitter = event.submitter;
        const submitButton = submitter instanceof HTMLButtonElement ? submitter : null;
        const feedback = document.createElement('p');
        feedback.className = 'message ajax-feedback';
        feedback.setAttribute('role', 'status');
        feedback.setAttribute('aria-live', 'polite');
        form.querySelector('.ajax-feedback')?.remove();
        form.prepend(feedback);

        if (submitButton) {
            submitButton.disabled = true;
        }
        feedback.textContent = 'Procesando solicitud...';

        try {
            const body = submitter
                ? new FormData(form, submitter)
                : new FormData(form);
            const response = await fetch(form.action, {
                method: 'POST',
                body,
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            let result;
            try {
                result = await response.json();
            } catch {
                throw new Error('El servidor devolvió una respuesta inesperada. Recarga la página e inténtalo otra vez.');
            }
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'No se pudo completar la operación.');
            }

            feedback.classList.add('success');
            feedback.textContent = result.message || 'Operación completada.';
            window.setTimeout(() => window.location.reload(), 500);
        } catch (error) {
            feedback.classList.add('error');
            feedback.textContent = error instanceof Error
                ? error.message
                : 'No se pudo conectar con el servidor. Revisa tu conexión e inténtalo nuevamente.';
            if (submitButton) {
                submitButton.disabled = false;
            }
        }
    });
});
