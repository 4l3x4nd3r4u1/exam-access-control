import { useEffect, useMemo, useRef, useState } from 'react';

import { BottomDrawer } from './BottomDrawer';
import { examAccessService } from '../services/examAccessService';
import { abbreviateExamType, formatExamType } from '../utils/examFormat';
import { EXAM_STATUS_LABEL, getExamStatus } from '../utils/examStatus';
import { normalizeText } from '../utils/searchHelper';
import type {
  ControlExam,
  ControlExamRoom,
  ControlExamStatus,
} from '../types/examAccess';

interface ExamSearchDrawerProps {
  isOpen: boolean;
  onClose: () => void;
  /** Examen elegido y el aula del usuario que actúa como punto de control. */
  onSelect: (exam: ControlExam, room: ControlExamRoom) => void;
}

const ALL = '';
const CONTROL_POINT_REFRESH_MS = 3000;

/** Tipos de examen del filtro, en el orden de tipo.png. */
const EXAM_TYPE_OPTIONS = [
  'PRIMER PARCIAL',
  'SEGUNDO PARCIAL',
  'EXAMEN FINAL',
  'SEGUNDA INSTANCIA',
  'EXAMEN DE MESA',
];

function StatusIcon({ status }: { status: ControlExamStatus }) {
  return (
    <svg
      className={`ec-status-icon is-${status.toLowerCase()}`}
      viewBox="0 0 24 24"
      role="img"
      aria-label={EXAM_STATUS_LABEL[status]}
    >
      <circle cx="12" cy="12" r="9" />
      {status === 'EN_CURSO' && <path d="m10 8.5 5 3.5-5 3.5Z" />}
      {status === 'PROXIMAMENTE' && <path d="M12 7v5l3 2" />}
      {status === 'FINALIZADO' && <path d="m8 12.5 3 3 5-6" />}
    </svg>
  );
}

function ExamSearchContent({
  onClose,
  onSelect,
}: Omit<ExamSearchDrawerProps, 'isOpen'>) {
  const [exams, setExams] = useState<ControlExam[]>([]);
  const [serverNow, setServerNow] = useState<number | null>(null);
  const serverClock = useRef<{ time: number; receivedAt: number } | null>(null);
  const [selectedExam, setSelectedExam] = useState<ControlExam | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [type, setType] = useState(ALL);
  const [status, setStatus] = useState<ControlExamStatus | typeof ALL>(ALL);
  const [year, setYear] = useState(ALL);
  const [claimingRoomId, setClaimingRoomId] = useState<string | null>(null);
  const [roomError, setRoomError] = useState<string | null>(null);

  useEffect(() => {
    let isMounted = true;
    let isRequestInFlight = false;
    let isInitialLoad = true;

    const loadExams = () => {
      if (isRequestInFlight) return;
      isRequestInFlight = true;

      examAccessService
        .getExams()
        .then(({ data: items, server_now }) => {
          if (!isMounted) return;

          const time = Date.parse(server_now);
          if (!Number.isFinite(time)) {
            throw new Error('No se pudo sincronizar la hora del servidor.');
          }
          serverClock.current = { time, receivedAt: performance.now() };
          setServerNow(time);
          setExams(items);
          setSelectedExam((current) => {
            if (!current) return current;

            return (
              items.find((exam) => exam.exam_id === current.exam_id) ?? current
            );
          });
          setError(null);
        })
        .catch((requestError: unknown) => {
          if (isMounted && isInitialLoad) {
            setError(
              requestError instanceof Error
                ? requestError.message
                : 'No se pudo cargar la lista de exámenes.',
            );
          }
        })
        .finally(() => {
          isRequestInFlight = false;
          if (isMounted && isInitialLoad) setIsLoading(false);
          isInitialLoad = false;
        });
    };

    loadExams();
    const refreshTimer = window.setInterval(
      loadExams,
      CONTROL_POINT_REFRESH_MS,
    );

    return () => {
      isMounted = false;
      window.clearInterval(refreshTimer);
    };
  }, []);

  useEffect(() => {
    const clock = serverClock.current;
    if (serverNow === null || !clock) return;

    const nextChange = exams.reduce((next, exam) => {
      const start = Date.parse(exam.starts_at ?? '');
      const end = Date.parse(exam.ends_at ?? '');
      if (start > serverNow && start < next) next = start;
      if (end > serverNow && end < next) next = end;
      return next;
    }, Infinity);
    if (!Number.isFinite(nextChange)) return;

    const elapsed = () => performance.now() - clock.receivedAt;
    const remaining = nextChange - (clock.time + elapsed());
    const timeout = window.setTimeout(() => {
      setServerNow(clock.time + elapsed());
    }, Math.min(Math.max(1, Math.ceil(remaining)), 2_147_483_647));
    return () => window.clearTimeout(timeout);
  }, [exams, serverNow]);

  const rows = useMemo(
    () =>
      exams.map((exam) => ({
        exam,
        status: getExamStatus(exam, new Date(serverNow ?? 0)),
        canInteract:
          exam.can_interact ?? exam.rooms.some((item) => item.can_interact),
      })),
    [exams, serverNow],
  );

  const years = useMemo(
    () =>
      [...new Set(exams.map((exam) => exam.date.slice(0, 4)))]
        .filter(Boolean)
        .sort()
        .reverse(),
    [exams],
  );

  const visibleRows = useMemo(() => {
    const query = normalizeText(search);

    return rows.filter((row) => {
      if (
        type !== ALL &&
        row.exam.exam_type.trim().toUpperCase() !== type
      ) {
        return false;
      }
      if (status !== ALL && row.status !== status) return false;
      if (year !== ALL && !row.exam.date.startsWith(year)) return false;
      if (!query) return true;

      return normalizeText(
        `${row.exam.subject_name} ${row.exam.group} ${row.exam.exam_type}`,
      ).includes(query);
    });
  }, [rows, search, type, status, year]);

  const closeDrawer = () => {
    setSelectedExam(null);
    setRoomError(null);
    onClose();
  };

  const selectRoom = async (room: ControlExamRoom) => {
    if (!selectedExam || !room.can_interact) return;

    const currentRoom = selectedExam.rooms.find((item) => item.occupied_by_me);
    if (currentRoom && currentRoom.room_id !== room.room_id) return;

    setClaimingRoomId(room.room_id);
    setRoomError(null);

    try {
      await examAccessService.claimControlPoint(
        selectedExam.exam_id,
        room.room_id,
      );
      onSelect(selectedExam, room);
    } catch (requestError: unknown) {
      setRoomError(
        requestError instanceof Error
          ? requestError.message
          : 'No se pudo ocupar el punto de control.',
      );
    } finally {
      setClaimingRoomId(null);
    }
  };

  if (selectedExam) {
    const selectedStatus = getExamStatus(selectedExam, new Date(serverNow ?? 0));
    const canSelectRoom =
      selectedStatus === 'EN_CURSO' &&
      (selectedExam.can_interact ??
        selectedExam.rooms.some((item) => item.can_interact));
    const ownRoomId = selectedExam.rooms.find(
      (room) => room.occupied_by_me,
    )?.room_id;

    return (
      <div className="cg-drawer">
        <div className="cg-subview-header">
          <button
            type="button"
            className="cg-back-button"
            onClick={() => {
              setRoomError(null);
              setSelectedExam(null);
            }}
            aria-label="Volver a la lista de exámenes"
          >
            ←
          </button>
          <div>
            <strong>{selectedExam.subject_name}</strong>
            <span>
              G{selectedExam.group} · {formatExamType(selectedExam.exam_type)}
            </span>
          </div>
        </div>

        {!canSelectRoom ? (
          <p className="cg-feedback">
            Solo puedes seleccionar un punto de control cuando el examen está
            en curso y tienes autorización.
          </p>
        ) : (
          <>
            <div className="cg-count">
              <span>Selecciona un punto de control</span>
              <strong>{selectedExam.rooms.length}</strong>
            </div>
            {roomError && (
              <p className="cg-feedback cg-error" role="alert">
                {roomError}
              </p>
            )}
            <div className="cg-list" role="list" aria-label="Puntos de control">
              {selectedExam.rooms.map((room) => {
                const occupiedOperators = room.occupied_operators ?? [];
                const occupiedByOther =
                  room.occupied === true && !room.occupied_by_me;
                const blockedByOwnSession =
                  ownRoomId !== undefined && room.room_id !== ownRoomId;
                const isClaiming = claimingRoomId === room.room_id;
                const occupancyLabel = room.occupied_by_me
                  ? `En uso por ti${occupiedOperators.length > 1 ? ` y ${occupiedOperators.length - 1} más` : ''}`
                  : occupiedOperators.length > 0
                    ? `En uso por ${occupiedOperators.length} operador(es)`
                    : room.occupied_by?.full_name
                      ? `En uso por ${room.occupied_by.full_name}`
                      : occupiedByOther
                        ? 'En uso'
                        : 'Libre';

                return (
                  <button
                    type="button"
                    role="listitem"
                    className={`cg-row cg-room-row${!room.can_interact || blockedByOwnSession ? ' is-disabled' : ''}`}
                    key={room.room_id}
                    disabled={
                      !room.can_interact ||
                      blockedByOwnSession ||
                      claimingRoomId !== null
                    }
                    onClick={() => void selectRoom(room)}
                    title={
                      blockedByOwnSession
                        ? 'Primero libera el punto de control que ya ocupas.'
                        : undefined
                    }
                  >
                    <span className="cg-row-name">{room.room_name}</span>
                    <span
                      className={`cg-room-state${occupiedOperators.length > 0 || occupiedByOther ? ' is-occupied' : ''}`}
                    >
                      {occupancyLabel}
                    </span>
                    <span className="cg-mine-arrow" aria-hidden="true">
                      {isClaiming ? '…' : room.occupied_by_me ? '✓' : '›'}
                    </span>
                  </button>
                );
              })}
            </div>
          </>
        )}

        <button type="button" className="cg-cancel" onClick={closeDrawer}>
          Cancelar
        </button>
      </div>
    );
  }

  return (
    <div className="cg-drawer">
      <label className="cg-search" htmlFor="ec-search-input">
        <svg viewBox="0 0 24 24" aria-hidden="true">
          <circle cx="11" cy="11" r="7" />
          <path d="m16 16 5 5" />
        </svg>

        <input
          id="ec-search-input"
          type="search"
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          placeholder="Buscar Materia"
          autoComplete="off"
        />

        {search && (
          <button type="button" onClick={() => setSearch('')}>
            limpiar
          </button>
        )}
      </label>

      <div className="cg-filters ec-filters">
        <label className="cg-term-select">
          <span className="cg-visually-hidden">Tipo</span>
          <select
            value={type}
            onChange={(event) => setType(event.target.value)}
            aria-label="Filtrar por tipo de examen"
          >
            <option value={ALL}>Tipo</option>
            {EXAM_TYPE_OPTIONS.map((item) => (
              <option value={item} key={item}>
                {formatExamType(item)}
              </option>
            ))}
          </select>
        </label>

        <label className="cg-term-select">
          <span className="cg-visually-hidden">Estado</span>
          <select
            value={status}
            onChange={(event) =>
              setStatus(event.target.value as ControlExamStatus | typeof ALL)
            }
            aria-label="Filtrar por estado"
          >
            <option value={ALL}>Estado</option>
            {(Object.keys(EXAM_STATUS_LABEL) as ControlExamStatus[]).map(
              (item) => (
                <option value={item} key={item}>
                  {EXAM_STATUS_LABEL[item]}
                </option>
              ),
            )}
          </select>
        </label>

        <label className="cg-term-select">
          <span className="cg-visually-hidden">Gestión</span>
          <select
            value={year}
            onChange={(event) => setYear(event.target.value)}
            aria-label="Filtrar por gestión"
          >
            <option value={ALL}>Gestión</option>
            {years.map((item) => (
              <option value={item} key={item}>
                {item}
              </option>
            ))}
          </select>
        </label>
      </div>

      <div className="cg-count">
        <span>Exámenes</span>
        <strong>{visibleRows.length}</strong>
      </div>

      <div className="cg-list" role="list" aria-label="Exámenes">
        {isLoading && <p className="cg-feedback">Cargando exámenes...</p>}

        {error && (
          <p className="cg-feedback cg-error" role="alert">
            {error}
          </p>
        )}

        {!isLoading &&
          !error &&
          visibleRows.map(({ exam, status: examStatus, canInteract }) => {
            const canOpen = examStatus === 'EN_CURSO' && canInteract;

            return (
              <button
                type="button"
                role="listitem"
                className={`cg-row${canOpen ? '' : ' is-disabled'}`}
                key={exam.exam_id}
                disabled={!canOpen}
                title={
                  canOpen
                    ? undefined
                    : !canInteract
                      ? 'No tienes autorización para controlar este examen.'
                      : 'Solo se pueden controlar exámenes en curso.'
                }
                onClick={() => {
                  setRoomError(null);
                  setSelectedExam(exam);
                }}
              >
                <span className="cg-row-name">{exam.subject_name}</span>
                <span className="cg-chip">G{exam.group}</span>
                <span className="cg-chip">
                  {abbreviateExamType(exam.exam_type)}
                </span>
                <StatusIcon status={examStatus} />
                {canOpen && <span className="cg-mine-arrow" aria-hidden="true">›</span>}
              </button>
            );
          })}

        {!isLoading && !error && visibleRows.length === 0 && (
          <p className="cg-feedback">No se encontraron exámenes.</p>
        )}
      </div>

      <button type="button" className="cg-cancel" onClick={closeDrawer}>
        Cancelar
      </button>
    </div>
  );
}

export function ExamSearchDrawer({
  isOpen,
  onClose,
  onSelect,
}: ExamSearchDrawerProps) {
  return (
    <BottomDrawer
      isOpen={isOpen}
      onClose={onClose}
      ariaLabel="Buscar examen para control de acceso"
    >
      {/* Se monta solo con el drawer abierto: cada apertura empieza limpia. */}
      <ExamSearchContent onClose={onClose} onSelect={onSelect} />
    </BottomDrawer>
  );
}
