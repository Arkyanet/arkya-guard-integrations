import React, { useEffect, useState } from 'react';
import { NavLink, useRouteMatch } from 'react-router-dom';
import http from '@/api/http';
import { ServerContext } from '@/state/server';

interface ProtectionStatus {
    visible: boolean;
    label: string;
}

const routePath = 'ip-protection';

export default () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data?.uuid);
    const match = useRouteMatch();
    const [status, setStatus] = useState<ProtectionStatus | null>(null);

    useEffect(() => {
        if (!uuid) {
            return;
        }
        let active = true;
        http.get<ProtectionStatus>(`/api/client/extensions/ipguard/servers/${uuid}/protection/status`)
            .then(({ data }) => {
                if (active) {
                    setStatus(data);
                }
            })
            .catch(() => {
                if (active) {
                    setStatus(null);
                }
            });

        return () => {
            active = false;
        };
    }, [uuid]);

    if (!status || !status.visible) {
        return null;
    }

    return <NavLink to={`${match.url.replace(/\/+$/, '')}/${routePath}`}>{status.label}</NavLink>;
};
