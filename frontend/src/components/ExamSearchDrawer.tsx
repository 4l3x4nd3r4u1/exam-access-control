import { useEffect, useMemo, useState } from 'react';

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
  const [selectedExam, setSelectedExam] = useState<ControlExam | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [type, setType] = useState(ALL);
  const [status, setStatus] = useState<ControlExamStatus | typeof ALL>(ALL);
  const [year, setYear] = useState(ALL);
  const [claimingRoomId, setClaimingRoomId] = useState<string | null>(null);
  const [releasingRoomId, setReleasingRoomId] = useState<string | null>(null);
  const [roomError, setRoomError] = useState<string | null>(null);

  useEffect(() => {
    let isMounted = true;

    examAccessService
      .getExams()
      .then((items) => {
        if (isMounted) setExams(items);
      })
      .catch((requestError: unknown) => {
        if (isMounted) {
          setError(
            requestError instanceof Error
              ? requestError.message
              : 'No se pudo cargar la lista de exámenes.',
          );
        }
      })
      .finally(() => {
        if (isMounted) setIsLoading(false);
      });

    return () => {
      isMounted = false;
    };
  }, []);

  const rows = useMemo(
    () =>
      exams.map((exam) => ({
        exam,
        status: getExamStatus(exam),
        canInteract:
          exam.can_interact ?? exam.rooms.some((item) => item.can_interact),
      })),
    [exams],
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
    if (!selectedExam || (room.occupied && !room.occupied_by_me)) return;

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

  const releaseRoom = async (room: ControlExamRoom) => {
    if (!selectedExam || !room.occupied_by_me) return;

    setReleasingRoomId(room.room_id);
    setRoomError(null);

    try {
      await examAccessService.releaseControlPoint(
        selectedExam.exam_id,
        room.room_id,
      );

      const clearRoom = (exam: ControlExam): ControlExam => ({
        ...exam,
        rooms: exam.rooms.map((item) =>
          item.room_id === room.room_id
            ? {
                ...item,
                occupied: false,
                occupied_by: null,
                occupied_by_me: false,
              }
            : item,
        ),
      });

      setExams((current) =>
        current.map((exam) =>
          exam.exam_id === selectedExam.exam_id ? clearRoom(exam) : exam,
        ),
      );
      setSelectedExam((current) => (current ? clearRoom(current) : current));
    } catch (requestError: unknown) {
      setRoomError(
        requestError instanceof Error
          ? requestError.message
          : 'No se pudo liberar el punto de control.',
      );
    } finally {
      setReleasingRoomId(null);
    }
  };

  if (selectedExam) {
    const selectedStatus = getExamStatus(selectedExam);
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
                const occupiedByOther =
                  room.occupied === true && room.occupied_by_me !== true;
                const blockedByOwnSession =
                  ownRoomId !== undefined && room.room_id !== ownRoomId;
                const isClaiming = claimingRoomId === room.room_id;
                const occupancyLabel = room.occupied_by_me && !blockedByOwnSession
                  ? 'En uso por ti'
                  : blockedByOwnSession
                    ? 'Ya ocupas otro punto'
                  : room.occupied_by?.full_name
                    ? `Ocupada por ${room.occupied_by.full_name}`
                    : occupiedByOther
                      ? 'Ocupada'
                      : 'Libre';

                return (
                  <button
                    type="button"
                    role="listitem"
                    className={`cg-row cg-room-row${occupiedByOther || blockedByOwnSession ? ' is-disabled' : ''}`}
                    key={room.room_id}
                    disabled={
                      occupiedByOther ||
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
                      className={`cg-room-state${occupiedByOther ? ' is-occupied' : ''}`}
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
            {selectedExam.rooms.some((room) => room.occupied_by_me) && (
              <button
                type="button"
                className="cg-release-button"
                disabled={releasingRoomId !== null}
                onClick={() => {
                  const currentRoom = selectedExam.rooms.find(
                    (room) => room.occupied_by_me,
                  );
                  if (currentRoom) void releaseRoom(currentRoom);
                }}
              >
                {releasingRoomId ? 'Liberando...' : 'Liberar mi punto de control'}
              </button>
            )}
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
