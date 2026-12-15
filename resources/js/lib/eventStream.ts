export interface ServerSentEvent {
    event: string;
    data: string;
}

/**
 * Read the server-sent events of a fetch response as they arrive.
 *
 * EventSource only supports GET requests, so this reads POST responses
 * such as the chat stream, which carries the visitor's API key in its body.
 */
export async function* readEventStream(
    response: Response,
): AsyncGenerator<ServerSentEvent> {
    if (response.body === null) {
        return;
    }

    const reader = response.body
        .pipeThrough(new TextDecoderStream())
        .getReader();
    let buffer = '';

    while (true) {
        const { value, done } = await reader.read();

        if (done) {
            return;
        }

        buffer += value.replace(/\r\n?/g, '\n');

        let boundary = buffer.indexOf('\n\n');

        while (boundary !== -1) {
            const block = buffer.slice(0, boundary);
            buffer = buffer.slice(boundary + 2);
            boundary = buffer.indexOf('\n\n');

            if (block.trim() !== '') {
                yield parseEvent(block);
            }
        }
    }
}

/**
 * Parse a single server-sent event block into its name and data.
 */
function parseEvent(block: string): ServerSentEvent {
    let event = 'message';
    const data: string[] = [];

    for (const line of block.split('\n')) {
        if (line.startsWith('event:')) {
            event = line.slice('event:'.length).trim();
        } else if (line.startsWith('data:')) {
            data.push(line.slice('data:'.length).replace(/^ /, ''));
        }
    }

    return { event, data: data.join('\n') };
}
