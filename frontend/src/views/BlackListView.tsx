import { useEffect, useState, useMemo, type FormEvent } from 'react';
import { BottomDrawer } from '../components/BottomDrawer';
import { blackListService } from '../services/blackListService';
import { normalizeText } from '../utils/searchHelper';
import type {
  BlackListStudent,
  BlackListDetail,
} from '../types/blackList';

interface BlackListViewProps {
  onBack: () => void;
  onLogout: () => void;
}

export function BlackListView({ onBack, onLogout }: BlackListViewProps) {
  const [students, setStudents] = useState<BlackListStudent[]>([]);
  const [search, setSearch] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [selectedStudentId, setSelectedStudentId] = useState<number | null>(
    null,
  );
  const [studentDetail, setStudentDetail] = useState<BlackListDetail | null>(
    null,
  );
  const [isDetailLoading, setIsDetailLoading] = useState(false);
  const [detailError, setDetailError] = useState<string | null>(null);

  const loadStudents = async (value = '') => {
    setIsLoading(true);
    setError(null);

    try {
      const result = await blackListService.getStudents({
        search: value.trim() || undefined,
        type: 'all',
      });
      setStudents(result.students);
    } catch (requestError) {
      setError(
        requestError instanceof Error
          ? requestError.message
          : 'No se pudo cargar la lista de estudiantes.',
      );
    } finally {
      setIsLoading(false);
    }
  };

  useEffect(() => {
    let isMounted = true;

    blackListService
      .getStudents({ type: 'all' })
      .then((result) => {
        if (isMounted) {
          setStudents(result.students);
        }
      })
      .catch((requestError) => {
        if (isMounted) {
          setError(
            requestError instanceof Error
              ? requestError.message
              : 'No se pudo cargar la lista de estudiantes.',
          );
        }
      })
      .finally(() => {
        if (isMounted) {
          setIsLoading(false);
        }
      });

    return () => {
      isMounted = false;
    };
  }, []);

  const handleSearchChange = (value: string) => {
    const validName = /^[\p{L}\s]*$/u.test(value);
    const validNumber = /^\d*$/.test(value);

    if (validName || validNumber) {
      setSearch(value);

      if (value.trim() === '') {
        loadStudents('');
      }
    }
  };

  const handleSearch = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    loadStudents(search.trim());
  };

  // Filtrado instantáneo en vivo (como en el resto del sistema: normalizeText, sin tildes, mayúsculas/minúsculas)
  const filteredStudents = useMemo(() => {
    const query = normalizeText(search);
    if (!query) return students;

    const isNumeric = /^\d+$/.test(query);

    return students.filter((student) => {
      if (isNumeric) {
        return (
          String(student.codigo_sis).includes(query) ||
          String(student.ci || '').includes(query)
        );
      }
      return normalizeText(student.nombre).includes(query);
    });
  }, [students, search]);

  const handleOpenStudent = async (userId: number) => {
    setSelectedStudentId(userId);
    setStudentDetail(null);
    setDetailError(null);
    setIsDetailLoading(true);

    try {
      const data = await blackListService.getStudentDetail(userId, 'all');
      setStudentDetail(data);
    } catch (requestError) {
      setDetailError(
        requestError instanceof Error
          ? requestError.message
          : 'No se pudieron obtener los antecedentes del estudiante.',
      );
    } finally {
      setIsDetailLoading(false);
    }
  };

  const handleBackToList = () => {
    setSelectedStudentId(null);
    setStudentDetail(null);
    setDetailError(null);
  };

  // HISTORIAL: pantalla completa idéntica a la vista original de HU 30
  if (selectedStudentId !== null) {
    const totalCount =
      studentDetail?.antecedentes?.length ??
      studentDetail?.total_inhabilitaciones ??
      studentDetail?.total_expulsiones ??
      0;

    return (
      <main className="app-shell blacklist-screen blacklist-detail-screen">
        <header className="blacklist-topbar">
          <button
            type="button"
            className="blacklist-back"
            onClick={handleBackToList}
            aria-label="Volver al listado"
          >
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <path d="M20 12H4M10 6l-6 6 6 6" />
            </svg>
          </button>

          <button
            type="button"
            className="blacklist-logout"
            onClick={onLogout}
            aria-label="Cerrar sesión"
          >
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <circle cx="12" cy="8" r="4.25" />
              <path d="M4.5 21c.85-4 3.3-6 7.5-6s6.65 2 7.5 6" />
            </svg>
          </button>
        </header>

        <section className="blacklist-heading">
          <h1>Antecedentes del estudiante</h1>

          {studentDetail && (
            <p>
              {totalCount}{' '}
              {totalCount === 1 ? 'antecedente' : 'antecedentes'}
            </p>
          )}
        </section>

        {isDetailLoading && (
          <p className="blacklist-feedback">
            Cargando antecedentes...
          </p>
        )}

        {detailError && (
          <section className="blacklist-feedback" role="alert">
            <p className="blacklist-error">{detailError}</p>

            <button
              type="button"
              className="blacklist-detail-back"
              onClick={handleBackToList}
            >
              Volver al listado
            </button>
          </section>
        )}

        {studentDetail && !isDetailLoading && (
          <section className="blacklist-detail">
            <div className="blacklist-student-data">
              <div>
                <span>Nombre completo</span>
                <strong>{studentDetail.nombre}</strong>
              </div>

              <div>
                <span>Código SIS</span>
                <strong>{studentDetail.codigo_sis}</strong>
              </div>

              <div>
                <span>Cédula de identidad</span>
                <strong>{studentDetail.ci || 'No registrado'}</strong>
              </div>
            </div>

            <h2>Historial de antecedentes</h2>

            {studentDetail.antecedentes.map((antecedent, index) => (
              <article
                className="blacklist-antecedent"
                key={`${antecedent.materia ?? 'm'}-${antecedent.fecha}-${index}`}
              >
                <div className="blacklist-antecedent-heading">
                  <strong>
                    {antecedent.nombre_materia || 'Materia no disponible'}
                  </strong>
                  <span>{antecedent.materia || 'Sin sigla'}</span>
                </div>

                <div className="blacklist-antecedent-info">
                  <p>
                    <span>Grupo:</span>{' '}
                    {antecedent.grupo || 'No disponible'}
                  </p>

                  <p>
                    <span>Gestión:</span>{' '}
                    {antecedent.gestion || 'No disponible'}
                  </p>

                  <p>
                    <span>Docente:</span>{' '}
                    {antecedent.docente || 'No disponible'}
                  </p>

                  <p>
                    <span>Fecha:</span>{' '}
                    {antecedent.fecha
                      ? new Date(antecedent.fecha).toLocaleString('es-BO')
                      : 'No disponible'}
                  </p>

                  {antecedent.aula && (
                    <p>
                      <span>Punto de control:</span>{' '}
                      {antecedent.aula}
                    </p>
                  )}

                  {antecedent.registrado_por &&
                    antecedent.registrado_por !== antecedent.docente && (
                      <p>
                        <span>Registrado por:</span>{' '}
                        {antecedent.registrado_por}
                      </p>
                    )}
                </div>

                <div className="blacklist-antecedent-reason">
                  <span>
                    {antecedent.origen === 'PUNTOS_CONTROL'
                      ? 'Motivo de expulsión desde Puntos de control'
                      : 'Motivo de inhabilitación'}
                  </span>
                  <p>
                    {antecedent.motivo || 'Sin motivo registrado'}
                  </p>
                </div>
              </article>
            ))}
          </section>
        )}
      </main>
    );
  }

  // LISTADO: presentado en BottomDrawer idéntico al mockup
  return (
    <BottomDrawer
      isOpen={true}
      onClose={onBack}
      ariaLabel="Estudiantes con antecedentes"
      className="blacklist-bottom-drawer"
    >
      <div className="app-shell blacklist-screen blacklist-list-screen">
        <header className="blacklist-topbar">
          <button
            type="button"
            className="blacklist-back"
            onClick={onBack}
            aria-label="Volver al panel"
          >
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <path d="M20 12H4M10 6l-6 6 6 6" />
            </svg>
          </button>

          <button
            type="button"
            className="blacklist-logout"
            onClick={onLogout}
            aria-label="Cerrar sesión"
          >
            <svg viewBox="0 0 24 24" aria-hidden="true">
              <circle cx="12" cy="8" r="4.25" />
              <path d="M4.5 21c.85-4 3.3-6 7.5-6s6.65 2 7.5 6" />
            </svg>
          </button>
        </header>

        <section className="blacklist-heading">
          <h1>Estudiantes con antecedentes</h1>
          <p>
            {filteredStudents.length}{' '}
            {filteredStudents.length === 1 ? 'estudiante' : 'estudiantes'}
          </p>
        </section>

        <form className="blacklist-search" onSubmit={handleSearch}>
          <svg viewBox="0 0 24 24" aria-hidden="true">
            <circle cx="10.8" cy="10.8" r="6.8" />
            <path d="m16 16 4.5 4.5" />
          </svg>

          <input
            type="text"
            value={search}
            onChange={(event) => handleSearchChange(event.target.value)}
            placeholder="Buscar por nombre, código SIS o CI"
            maxLength={150}
            aria-label="Buscar estudiante"
          />

          <button type="submit" disabled={isLoading}>
            Buscar
          </button>
        </form>

        <section
          className="blacklist-list"
          aria-label="Estudiantes con antecedentes"
        >
          <div className="blacklist-list-header">
            <span>Estudiante</span>
            <span>Código SIS</span>
            <span>Antecedentes</span>
          </div>

          {isLoading && (
            <p className="blacklist-feedback">
              Cargando estudiantes...
            </p>
          )}

          {error && (
            <p
              className="blacklist-feedback blacklist-error"
              role="alert"
            >
              {error}
            </p>
          )}

          {!isLoading && !error && filteredStudents.length === 0 && (
            <p className="blacklist-feedback">
              {search.trim()
                ? 'No se encontraron coincidencias para tu búsqueda.'
                : 'No hay estudiantes inhabilitados registrados.'}
            </p>
          )}

          {!isLoading &&
            !error &&
            filteredStudents.map((student) => {
              const count =
                student.total_inhabilitaciones ||
                student.total_expulsiones ||
                0;

              return (
                <button
                  type="button"
                  className="blacklist-list-row"
                  key={student.user_id}
                  onClick={() => handleOpenStudent(student.user_id)}
                >
                  <div>
                    <strong>{student.nombre}</strong>
                    <small>CI: {student.ci || 'No registrado'}</small>
                  </div>

                  <span>{student.codigo_sis}</span>
                  <span>{count}</span>
                </button>
              );
            })}
        </section>
      </div>
    </BottomDrawer>
  );
}
