let sequence = 0;

export function setDialogContent(dialog, title, body, { form = false, message = false } = {}) {
    const id = "inspection-dialog-title-" + ++sequence;
    const tag = message ? "p" : "h2";
    const escapedTitle = String(title).replace(/[&<>"']/g, (char) =>
        ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char],
    );
    const content = `<${tag} id="${id}">${escapedTitle}</${tag}>${body}`;
    dialog.setAttribute("aria-labelledby", id);
    dialog.innerHTML = form ? `<form>${content}</form>` : content;
}
