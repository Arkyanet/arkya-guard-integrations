import React, { useEffect, useState } from 'react';
import tw from 'twin.macro';
import http from '@/api/http';
import { ServerContext } from '@/state/server';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import Spinner from '@/components/elements/Spinner';

interface ProtectionTarget {
    id: number;
    address: string;
}

interface ProtectionPage {
    state: 'ok' | 'none' | 'unavailable';
    title: string;
    message?: string;
    targets: ProtectionTarget[];
    selected: number | null;
    url: string | null;
    texts: Record<string, string>;
}

const fallbackMessage = () =>
    (navigator.language || '').toLowerCase().startsWith('fr')
        ? 'Protection indisponible pour le moment'
        : 'Protection unavailable for now';

export default () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data!.uuid);
    const [page, setPage] = useState<ProtectionPage | null>(null);
    const [failed, setFailed] = useState(false);
    const [selected, setSelected] = useState<number | null>(null);

    useEffect(() => {
        let active = true;
        setFailed(false);
        const query = selected === null ? '' : `?allocation=${selected}`;
        http.get<ProtectionPage>(`/api/client/extensions/ipguard/servers/${uuid}/protection${query}`)
            .then(({ data }) => {
                if (active) {
                    setPage(data);
                }
            })
            .catch(() => {
                if (active) {
                    setFailed(true);
                }
            });

        return () => {
            active = false;
        };
    }, [uuid, selected]);

    const texts = page?.texts ?? {};
    const targets = page?.targets ?? [];

    return (
        <ServerContentBlock title={page?.title ?? 'Protection'}>
            {targets.length > 1 && (
                <div css={tw`mb-4`}>
                    <label css={tw`block text-xs uppercase text-neutral-200 mb-1`} htmlFor={'protection-address'}>
                        {texts.address}
                    </label>
                    <select
                        id={'protection-address'}
                        css={tw`bg-neutral-600 border border-neutral-500 rounded p-2 text-sm text-neutral-200`}
                        value={page?.selected ?? ''}
                        onChange={(event) => setSelected(Number(event.currentTarget.value))}
                    >
                        {targets.map((target) => (
                            <option key={target.id} value={target.id}>
                                {target.address}
                            </option>
                        ))}
                    </select>
                </div>
            )}
            {failed || page?.state === 'unavailable' ? (
                <p css={tw`text-sm text-neutral-300`}>{page?.message ?? fallbackMessage()}</p>
            ) : !page ? (
                <Spinner size={'large'} centered />
            ) : page.state !== 'ok' || !page.url ? (
                <p css={tw`text-sm text-neutral-300`}>{texts.none}</p>
            ) : (
                <iframe
                    key={page.url}
                    src={page.url}
                    title={texts.frame}
                    referrerPolicy={'no-referrer'}
                    sandbox={'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox'}
                    css={tw`w-full border-0 rounded bg-neutral-700`}
                    style={{ minHeight: '75vh' }}
                />
            )}
        </ServerContentBlock>
    );
};
