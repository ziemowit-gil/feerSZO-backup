// BigBlueButton open source conferencing system - http://www.bigbluebutton.org/.
//
// Copyright (c) 2022 BigBlueButton Inc. and by respective authors (see below).
//
// This program is free software; you can redistribute it and/or modify it under the
// terms of the GNU Lesser General Public License as published by the Free Software
// Foundation; either version 3.0 of the License, or (at your option) any later
// version.
//
// Greenlight is distributed in the hope that it will be useful, but WITHOUT ANY
// WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
// PARTICULAR PURPOSE. See the GNU Lesser General Public License for more details.
//
// You should have received a copy of the GNU Lesser General Public License along
// with Greenlight; if not, see <http://www.gnu.org/licenses/>.
//
// FEER: own keyword as access code (docker/bbb/greenlight-custom in feerSZO).

import React, { useState } from 'react';
import PropTypes from 'prop-types';
import {
  Button, Form, Row, Stack,
} from 'react-bootstrap';
import {
  TrashIcon, Square2StackIcon, ArrowPathIcon, PencilSquareIcon,
} from '@heroicons/react/24/outline';
import { toast } from 'react-toastify';
import { useTranslation } from 'react-i18next';

const CODE_PATTERN = /^[\p{L}\p{N}_-]{4,32}$/u;

export default function AccessCodeRow({
  settingName, description, code, updateMutation: useUpdateAPI, config,
}) {
  const { t } = useTranslation();
  const updateAPI = useUpdateAPI();
  const inputId = `access-code-${settingName}`;
  const hintId = `${inputId}-hint`;
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState('');
  const [error, setError] = useState('');

  const handleGenerateCode = () => updateAPI.mutate({ settingName, settingValue: true });
  const handleDeleteCode = () => updateAPI.mutate({ settingName, settingValue: false });

  const startEditing = () => {
    setDraft(code || '');
    setError('');
    setEditing(true);
  };

  const handleSaveCustom = (event) => {
    event.preventDefault();
    const value = draft.trim();
    if (!CODE_PATTERN.test(value)) {
      setError(t('room.settings.custom_code_invalid', 'Kod musi mieć od 4 do 32 znaków: litery, cyfry, - albo _ (bez spacji).'));
      return;
    }
    updateAPI.mutate(
      { settingName, settingValue: value },
      { onSuccess: () => setEditing(false) },
    );
  };

  const copyAccessCode = (copiedCode) => {
    navigator.clipboard.writeText(copiedCode);
    toast.success(t('toast.success.room.access_code_copied'));
  };

  if (config === 'false') {
    return null;
  }

  const deleteButton = ['optional', 'default_enabled'].includes(config) ? (
    <Button
      variant="icon"
      onClick={handleDeleteCode}
      aria-label={t('room.settings.delete_code', 'Usuń kod')}
      title={t('room.settings.delete_code', 'Usuń kod')}
    >
      <TrashIcon className="hi-s text-muted" aria-hidden="true" />
    </Button>
  ) : null;

  const customButtonLabel = t('room.settings.custom_code', 'Ustaw własny kod');

  if (editing) {
    return (
      <Row className="my-3">
        <Form onSubmit={handleSaveCustom} noValidate>
          <Form.Label htmlFor={inputId} className="h6 text-brand">{description}</Form.Label>
          <Stack direction="horizontal" gap={2}>
            <Form.Control
              id={inputId}
              type="text"
              value={draft}
              maxLength={32}
              autoComplete="off"
              autoFocus
              isInvalid={!!error}
              aria-describedby={hintId}
              onChange={(e) => { setDraft(e.target.value); setError(''); }}
            />
            <Button type="submit" variant="brand" disabled={updateAPI.isLoading}>
              {t('save', 'Zapisz')}
            </Button>
            <Button variant="neutral" onClick={() => setEditing(false)}>
              {t('cancel', 'Anuluj')}
            </Button>
          </Stack>
          <Form.Text id={hintId} className={error ? 'text-danger' : 'text-muted'} role={error ? 'alert' : undefined}>
            {error || t('room.settings.custom_code_hint', 'Własne słowo, np. wiosna2027. Wielkość liter przy wpisywaniu nie ma znaczenia.')}
          </Form.Text>
        </Form>
      </Row>
    );
  }

  return (
    <Row className="my-3">
      <h6 className="text-brand">{description}</h6>
      {
        code
          ? (
            <Stack direction="horizontal">
              <div className="access-code-input w-100">
                <input type="text" className="form-control" value={code} readOnly aria-label={description} />
                <Button
                  variant="icon"
                  className="mt-1"
                  onClick={() => copyAccessCode(code)}
                  aria-label={t('room.settings.copy_code', 'Kopiuj kod')}
                  title={t('room.settings.copy_code', 'Kopiuj kod')}
                >
                  <Square2StackIcon className="hi-s text-muted" aria-hidden="true" />
                </Button>
              </div>
              <Button
                variant="icon"
                className="ms-3"
                onClick={startEditing}
                aria-label={customButtonLabel}
                title={customButtonLabel}
              >
                <PencilSquareIcon className="hi-s text-muted" aria-hidden="true" />
              </Button>
              <Button
                variant="icon"
                className="mx-3"
                onClick={handleGenerateCode}
                aria-label={t('room.settings.regenerate_code', 'Wygeneruj nowy kod')}
                title={t('room.settings.regenerate_code', 'Wygeneruj nowy kod')}
              >
                <ArrowPathIcon className="hi-s text-muted" aria-hidden="true" />
              </Button>
              {deleteButton}
            </Stack>
          )
          : (
            <Stack direction="horizontal" gap={2}>
              <Button
                variant="brand-outline"
                onClick={handleGenerateCode}
              >
                { t('room.settings.generate') }
              </Button>
              <Button
                variant="brand-outline"
                onClick={startEditing}
              >
                {customButtonLabel}
              </Button>
            </Stack>
          )
      }
    </Row>
  );
}
AccessCodeRow.defaultProps = {
  code: '',
  config: 'false',
};

AccessCodeRow.propTypes = {
  code: PropTypes.string,
  config: PropTypes.string,
  settingName: PropTypes.string.isRequired,
  description: PropTypes.string.isRequired,
  updateMutation: PropTypes.func.isRequired,
};
