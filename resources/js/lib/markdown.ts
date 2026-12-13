import DOMPurify from 'dompurify';
import { marked } from 'marked';

/**
 * Render Markdown written by the AI model into sanitized HTML,
 * keeping single line breaks as the model wrote them.
 */
export function renderMarkdown(markdown: string): string {
    return DOMPurify.sanitize(
        marked.parse(markdown, { async: false, breaks: true }),
    );
}
