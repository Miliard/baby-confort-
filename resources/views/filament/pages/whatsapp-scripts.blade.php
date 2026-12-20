{{-- Scripts de la pantalla de WhatsApp. Van al final del <body> una sola vez (render
     hook en AppServiceProvider): antes iban dentro del componente y viajaban en cada
     clic y cada refresco (~50 KB cada vez). --}}
<script>
    // ── Deslizar un mensaje para responderlo ─────────────────────────────────
    // Como en WhatsApp: se arrastra el globo hacia la derecha y suelta. Mucho
    // más cómodo que buscar la flechita, sobre todo en el teléfono.
    (function () {
        var globo = null;      // el que se está arrastrando
        var desdeX = 0, desdeY = 0;
        var corrido = 0;
        var horizontal = null; // todavía no se sabe si es gesto lateral

        var UMBRAL = 55;       // cuánto hay que correrlo para que cuente

        function pista(g, x) {
            g.style.transform = x ? 'translateX(' + x + 'px)' : '';
            g.style.transition = x ? 'none' : 'transform .18s ease-out';
        }

        document.addEventListener('touchstart', function (e) {
            if (e.touches.length !== 1) return;

            var g = e.target.closest && e.target.closest('.wa-glo');
            if (!g || !g.querySelector('.wa-resp-btn')) return;

            globo = g;
            desdeX = e.touches[0].clientX;
            desdeY = e.touches[0].clientY;
            corrido = 0;
            horizontal = null;
        }, { passive: true });

        document.addEventListener('touchmove', function (e) {
            if (!globo) return;

            var dx = e.touches[0].clientX - desdeX;
            var dy = e.touches[0].clientY - desdeY;

            // La primera vez que se mueve de verdad se decide qué gesto es.
            // Si arrancó vertical, es scroll y no hay que estorbarlo.
            if (horizontal === null) {
                if (Math.abs(dx) < 8 && Math.abs(dy) < 8) return;
                horizontal = Math.abs(dx) > Math.abs(dy) * 1.4;

                if (!horizontal) { globo = null; return; }
            }

            // Solo hacia la derecha, y con freno al final para que se sienta.
            corrido = Math.max(0, Math.min(dx, 90));
            if (corrido > 70) corrido = 70 + (corrido - 70) * 0.35;

            pista(globo, corrido);
        }, { passive: true });

        function soltar() {
            if (!globo) return;

            var g = globo;
            globo = null;

            pista(g, 0);

            if (corrido >= UMBRAL) {
                var boton = g.querySelector('.wa-resp-btn');
                if (boton) boton.click();

                // Un golpecito para confirmar, si el teléfono lo permite.
                try { if (navigator.vibrate) navigator.vibrate(18); } catch (err) {}
            }

            corrido = 0;
        }

        document.addEventListener('touchend', soltar, { passive: true });
        document.addEventListener('touchcancel', soltar, { passive: true });
    })();

    // ── Avisar cuando cae un mensaje ─────────────────────────────────────────
    // Suena, avisa el navegador y pone el número en el título de la pestaña.
    // Todo esto funciona con el panel abierto. Con el panel cerrado, el aviso
    // te lo sigue dando tu WhatsApp Business del teléfono.
    // ── Ir al mensaje citado ─────────────────────────────────────────────────
    // Si ya está en pantalla, se desliza hasta él y se ilumina. Si es más viejo
    // que lo cargado, se le pide al panel que cargue hasta ese mensaje, y al
    // volver (evento "wa-ir") se hace lo mismo.
    function waResaltar(id) {
        var el = document.getElementById('wa-msg-' + id);
        if (!el) return false;
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        el.classList.remove('wa-resalta');
        void el.offsetWidth;            // para que la animación arranque de nuevo
        el.classList.add('wa-resalta');
        setTimeout(function () { el.classList.remove('wa-resalta'); }, 1900);
        return true;
    }
    window.waIrA = function (id, wire) {
        if (waResaltar(id)) return;
        if (wire) wire.irAMensaje(id);
    };
    window.addEventListener('wa-ir', function (e) {
        var id = (e.detail && (e.detail.id || (e.detail[0] && e.detail[0].id))) || null;
        if (!id) return;
        // Después de que el panel dibuje los mensajes nuevos.
        setTimeout(function () { waResaltar(id); }, 250);
    });
    // "Ver mensajes anteriores": que la pantalla se quede en el mensaje que
    // estabas viendo arriba, en vez de saltar al final.
    window.addEventListener('wa-quedarse', function (e) {
        var id = (e.detail && (e.detail.id || (e.detail[0] && e.detail[0].id))) || null;
        if (!id) return;
        setTimeout(function () {
            var el = document.getElementById('wa-msg-' + id);
            if (el) el.scrollIntoView({ block: 'start' });
        }, 250);
    });

    var waPedirPermiso;
    var waProbarSonido;

    (function () {
        var ultimoN   = null;   // cuántos sin leer había la vez anterior
        var ultimoId  = null;   // el id del último mensaje entrante
        var tituloBase = document.title;
        var audio = null;

        // El navegador no deja sonar nada hasta que la persona toca algo.
        //
        // Antes esto se enganchaba con {once:true}: se preparaba en el primer
        // toque y listo. El problema es que un contexto de audio se puede
        // SUSPENDER solo más adelante —cuando la pestaña pasa a segundo plano
        // un rato largo, que es exactamente lo que hacés vos— y ahí quedaba
        // suspendido para siempre, porque el enganche ya se había gastado.
        //
        // Ahora escucha siempre y lo despierta en cada toque. Cuesta nada.
        function prepararAudio() {
            try {
                if (!audio) {
                    var AC = window.AudioContext || window.webkitAudioContext;
                    if (AC) audio = new AC();
                }
                if (audio && audio.state === 'suspended') audio.resume();
            } catch (e) {}
        }

        document.addEventListener('click', prepararAudio);
        document.addEventListener('touchstart', prepararAudio, { passive: true });
        document.addEventListener('keydown', prepararAudio);

        // Al volver a la pestaña, despertarlo sin esperar a que toques algo.
        document.addEventListener('visibilitychange', function () {
            if (!document.hidden) prepararAudio();
        });

        /**
         * El timbre.
         *
         * Cambió por completo. El de antes eran dos notas de onda senoidal a
         * volumen 0.25: la senoidal es la onda más limpia y más blanda que
         * existe, y en un cuarto con ruido, o con el teléfono en la mesa, se
         * pierde. Sonaba, pero no llamaba.
         *
         * Este son tres notas que SUBEN, repetidas dos veces, con onda
         * triangular —que tiene armónicos y por eso se abre paso— y al doble
         * de volumen. Subir es lo que hace que se oiga como un llamado y no
         * como un clic del sistema.
         *
         * Y lo importante: antes se hacía "resume()" y se programaban las
         * notas en el mismo renglón. resume() tarda, así que las notas
         * quedaban programadas contra un reloj todavía detenido y muchas veces
         * no sonaba nada. Ahora se espera a que despierte y recién ahí se
         * programan.
         */
        function sonar() {
            if (!audio) { prepararAudio(); }
            if (!audio) return;

            var tocar = function () {
                try {
                    var t0 = audio.currentTime + 0.02;

                    // Sol - Do - Mi, y otra vez. Un arpegio que sube.
                    var notas = [
                        [784,  0.00], [1046, 0.11], [1318, 0.22],
                        [784,  0.42], [1046, 0.53], [1318, 0.64],
                    ];

                    notas.forEach(function (n) {
                        var osc = audio.createOscillator();
                        var vol = audio.createGain();

                        osc.type = 'triangle';
                        osc.frequency.value = n[0];

                        var t = t0 + n[1];

                        vol.gain.setValueAtTime(0.0001, t);
                        vol.gain.exponentialRampToValueAtTime(0.5, t + 0.015);
                        vol.gain.exponentialRampToValueAtTime(0.0001, t + 0.16);

                        osc.connect(vol);
                        vol.connect(audio.destination);

                        osc.start(t);
                        osc.stop(t + 0.18);
                    });
                } catch (e) {}
            };

            try {
                if (audio.state === 'suspended') {
                    // resume() devuelve una promesa: hay que esperarla. En
                    // navegadores viejos no la devuelve, y ahí se toca igual.
                    var p = audio.resume();
                    p && p.then ? p.then(tocar).catch(function () {}) : tocar();
                } else {
                    tocar();
                }
            } catch (e) {}
        }

        // Para el botón de probar: suena y además vibra, si el teléfono deja.
        waProbarSonido = function () {
            prepararAudio();
            sonar();
            try { if (navigator.vibrate) navigator.vibrate([90, 60, 90]); } catch (e) {}
        };

        function avisar(cuantos) {
            sonar();

            if (!('Notification' in window) || Notification.permission !== 'granted') return;

            try {
                var n = new Notification('Baby-Confort · mensajes', {
                    // Puede ser 0: pasa cuando el mensaje entra en el chat que
                    // tenés abierto, que se marca como leído en el acto. Ahí
                    // "Tenés 0 sin leer" sería absurdo.
                    body: cuantos === 0
                        ? 'Entró un mensaje nuevo'
                        : (cuantos === 1
                            ? 'Tenés 1 conversación sin leer'
                            : 'Tenés ' + cuantos + ' conversaciones sin leer'),
                    icon: '/favicon-192.png',
                    tag: 'baby-confort-wa',   // no apila veinte avisos
                    renotify: true
                });

                n.onclick = function () { window.focus(); n.close(); };
            } catch (e) {}
        }

        function revisar() {
            var marca = document.getElementById('wa-sinleer');
            if (!marca) return;

            var ahora = parseInt(marca.getAttribute('data-n')   || '0', 10);
            var id    = parseInt(marca.getAttribute('data-ult') || '0', 10);

            // El título de la pestaña, para verlo sin cambiar de ventana.
            document.title = ahora > 0 ? '(' + ahora + ') ' + tituloBase : tituloBase;

            // La primera vuelta solo toma nota: no suena al abrir el panel.
            if (ultimoId === null) { ultimoId = id; ultimoN = ahora; return; }

            /*
             * El disparador es el ID, no el contador.
             *
             * Contar conversaciones sin leer fallaba justo cuando más falta
             * hace. Si tenés el chat abierto, ese chat se marca como leído y
             * el número NO sube: entraba el mensaje y no sonaba nada. Lo mismo
             * si el mismo cliente manda tres seguidos — es una sola
             * conversación, el contador no se mueve.
             *
             * Un id siempre crece. Si es mayor que el de la vuelta anterior,
             * entró algo, y punto.
             */
            if (id > ultimoId) avisar(ahora);

            ultimoId = id;
            ultimoN  = ahora;
        }

        function verBotonPermiso() {
            var b = document.getElementById('wa-permiso');
            if (!b) return;

            var falta = ('Notification' in window) && Notification.permission === 'default';
            b.style.display = falta ? 'block' : 'none';
        }

        /**
         * Deja el teléfono listo para recibir avisos con la aplicación cerrada.
         *
         * Son tres pasos: permiso, instalar el trabajador en segundo plano, y
         * registrar este dispositivo en el servidor. Si algo falla, al menos
         * quedan el sonido y el aviso con el panel abierto.
         */
        function registrarEnSegundoPlano() {
            if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;

            navigator.serviceWorker.register('/sw.js')
                .then(function (reg) {
                    return fetch('{{ route('push.clave') }}', { credentials: 'include' })
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            if (!d.clave) throw new Error('sin clave');

                            return reg.pushManager.getSubscription().then(function (vieja) {
                                if (vieja) return vieja;

                                return reg.pushManager.subscribe({
                                    userVisibleOnly: true,
                                    applicationServerKey: enBytes(d.clave)
                                });
                            });
                        });
                })
                .then(function (sus) {
                    var j = sus.toJSON();

                    return fetch('{{ route('push.suscribir') }}', {
                        method: 'POST',
                        credentials: 'include',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}'
                        },
                        body: JSON.stringify({
                            endpoint: sus.endpoint,
                            p256dh: j.keys ? j.keys.p256dh : null,
                            auth:   j.keys ? j.keys.auth   : null
                        })
                    });
                })
                .catch(function (e) {
                    console.log('Avisos en segundo plano no disponibles:', e);
                });
        }

        // La clave viene en texto y el navegador la quiere en bytes.
        function enBytes(base64) {
            var relleno = '='.repeat((4 - base64.length % 4) % 4);
            var limpio = (base64 + relleno).replace(/-/g, '+').replace(/_/g, '/');
            var crudo = atob(limpio);
            var bytes = new Uint8Array(crudo.length);

            for (var i = 0; i < crudo.length; i++) bytes[i] = crudo.charCodeAt(i);
            return bytes;
        }

        waPedirPermiso = function () {
            prepararAudio();
            sonar();   // para que se escuche cómo suena

            if (!('Notification' in window)) {
                alert('Este navegador no permite avisos. Igual vas a escuchar el sonido.');
                verBotonPermiso();
                return;
            }

            Notification.requestPermission().then(function (r) {
                verBotonPermiso();
                if (r === 'granted') registrarEnSegundoPlano();
            });
        };

        // Si el permiso ya estaba dado de antes, se registra sin preguntar.
        if (('Notification' in window) && Notification.permission === 'granted') {
            setTimeout(registrarEnSegundoPlano, 1200);
        }

        function enganchar() {
            if (!window.Livewire || !window.Livewire.hook) return false;
            // 'morphed' = una vez por actualización. Antes era 'morph.updated', que se
            // disparaba por CADA elemento cambiado (más de mil por clic): eso trababa la pantalla.
            window.Livewire.hook('morphed', function () {
                setTimeout(function () { revisar(); verBotonPermiso(); }, 0);
            });
            return true;
        }

        if (!enganchar()) document.addEventListener('livewire:init', enganchar);

        setTimeout(function () { revisar(); verBotonPermiso(); }, 400);
    })();

    // ── Las filas que se deslizan, también con el mouse ──────────────────────
    // En el teléfono se arrastran con el dedo. En la computadora no había con
    // qué: la barra de desplazamiento está escondida a propósito. Así que la
    // rueda del mouse mueve de lado, y además se puede arrastrar.
    (function () {
        var FILAS = '.wa-cab, .wa-filtros';

        document.addEventListener('wheel', function (e) {
            var fila = e.target.closest && e.target.closest(FILAS);
            if (!fila) return;
            if (fila.scrollWidth <= fila.clientWidth) return;   // entra entera

            // Si el gesto ya es horizontal (trackpad), se deja como está.
            if (Math.abs(e.deltaX) > Math.abs(e.deltaY)) return;

            fila.scrollLeft += e.deltaY;
            e.preventDefault();
        }, { passive: false });

        // Arrastrar con el botón izquierdo, como si fuera el dedo.
        var arrastrando = null, desdeX = 0, desdeScroll = 0, movio = false;

        document.addEventListener('mousedown', function (e) {
            var fila = e.target.closest && e.target.closest(FILAS);
            if (!fila || fila.scrollWidth <= fila.clientWidth) return;

            arrastrando = fila;
            desdeX = e.clientX;
            desdeScroll = fila.scrollLeft;
            movio = false;
        });

        document.addEventListener('mousemove', function (e) {
            if (!arrastrando) return;

            var dx = e.clientX - desdeX;
            if (Math.abs(dx) > 3) movio = true;

            arrastrando.scrollLeft = desdeScroll - dx;
            if (movio) e.preventDefault();
        });

        document.addEventListener('click', function (e) {
            // Si venía de arrastrar, no cuenta como clic en el botón de abajo.
            if (movio) { e.stopPropagation(); e.preventDefault(); movio = false; }
        }, true);

        document.addEventListener('mouseup', function () { arrastrando = null; });
        document.addEventListener('mouseleave', function () { arrastrando = null; });

        // La manito solo donde de verdad sobra contenido.
        function marcarDeslizables() {
            document.querySelectorAll(FILAS).forEach(function (f) {
                f.classList.toggle('wa-desliza', f.scrollWidth > f.clientWidth + 2);
            });
        }

        function engancharMarca() {
            if (!window.Livewire || !window.Livewire.hook) return false;
            window.Livewire.hook('morphed', function () {
                setTimeout(marcarDeslizables, 0);
            });
            return true;
        }

        if (!engancharMarca()) document.addEventListener('livewire:init', engancharMarca);
        window.addEventListener('resize', marcarDeslizables);
        setTimeout(marcarDeslizables, 300);
    })();

    // ── Que el chat siga la lectura ──────────────────────────────────────────
    // Baja solo cuando llega o se manda un mensaje, PERO solo si ya estabas
    // mirando el final. Si estás leyendo algo de más arriba, no te arrastra.
    (function () {
        var ultimaConv = null;
        var ultimoAlto = 0;

        /*
         * Si estabas mirando el final, guardado APARTE del elemento.
         *
         * Acá estaba el problema de la orden de envío. Al mandarla, el panel
         * vuelve de la pestaña del pedido a la del chat, y Livewire no
         * remienda la conversación: la construye de nuevo. El elemento que
         * aparece es otro, y uno recién nacido tiene scrollTop en 0.
         *
         * La cuenta de abajo entonces miraba ese 0 y concluía "está leyendo
         * arriba, no lo muevas". Y ahí te dejaba: al principio de la
         * conversación, con toda la historia por delante.
         *
         * Con el dato guardado afuera, da igual que el elemento se vaya: la
         * intención tuya sobrevive al redibujado.
         */
        var estabaAbajo = true;

        /*
         * Tolerancia para considerarte "al final": 60 px, menos de un renglón
         * y medio. Era 140, y en el teléfono eso es casi un globo entero: subías
         * un poquito para leer y el panel seguía creyendo que estabas abajo,
         * así que al entrar cualquier mensaje te bajaba de golpe.
         */
        var CERCA = 60;

        // La última vez que moviste el chat con el dedo, la rueda o la barra.
        // Mientras lo estés moviendo (y un ratito después) no se te baja nada.
        var tocadoEn = 0;
        var QUIETO = 2500;   // ms

        var mandadoEn = 0;

        function distancia(chat) {
            return chat.scrollHeight - chat.scrollTop - chat.clientHeight;
        }

        function bajar(chat) {
            chat.scrollTop = chat.scrollHeight;
            ultimoAlto = chat.scrollHeight;
            estabaAbajo = true;
        }

        function alFondo(forzar) {
            var chat = document.querySelector('.wa-chat');
            if (!chat) return;

            var conv = chat.getAttribute('data-conv');

            // ¿Es el mismo elemento de antes o uno recién creado?
            // La marca se pega al nodo: si Livewire lo reemplaza, el nuevo
            // viene sin ella. Es la única forma de enterarse.
            var nuevo = !chat.waVisto;
            chat.waVisto = true;

            // Conversación recién abierta: siempre al último mensaje.
            if (conv !== ultimaConv) {
                ultimaConv = conv;
                mandadoEn = 0;
                bajar(chat);
                return;
            }

            var crecio = chat.scrollHeight > ultimoAlto;
            ultimoAlto = chat.scrollHeight;

            // Acabás de mandar algo (Enter o Enviar) y ya apareció: se baja
            // para que lo veas. Solo cuando APARECE (crece), no a cada refresco:
            // si no, durante esos segundos no se podía subir.
            var mandaste = mandadoEn && (Date.now() - mandadoEn) < 10000;
            if (forzar || (mandaste && crecio)) {
                if (mandaste && crecio) mandadoEn = 0;
                bajar(chat);
                return;
            }

            // Lo estás moviendo vos ahora mismo: no se toca.
            if (Date.now() - tocadoEn < QUIETO) return;

            // Misma conversación, elemento nuevo: su scrollTop es 0 y no dice
            // nada. Se usa lo que se venía recordando.
            if (nuevo) {
                if (estabaAbajo) bajar(chat);
                return;
            }

            // Entró algo y estabas al final (según lo último que hiciste,
            // no según la medida de después, que ya incluye lo nuevo).
            if (crecio && estabaAbajo) bajar(chat);
        }

        // Se llama al apretar Enter o Enviar: baja ya, sin esperar al servidor.
        window.waAlMandar = function () {
            mandadoEn = Date.now();
            tocadoEn = 0;
            var chat = document.querySelector('.wa-chat');
            if (chat) bajar(chat);
        };

        // ⚡ Como en WhatsApp: tu mensaje aparece en el chat AL INSTANTE, con 🕓,
        // sin esperar al servidor. Cuando llega la respuesta, Livewire lo cambia
        // por el de verdad (con sus ✓). El cuadro lo vacía el servidor al
        // confirmar: si el envío falla, tu texto sigue ahí y no se pierde.
        window.waProvisorio = function () {
            try {
                var caja = document.querySelector('.wa-escribir');
                var chat = document.querySelector('.wa-chat');
                if (!caja || !chat) return;
                var t = (caja.value || '').trim();
                if (!t || t.charAt(0) === '/') return;
                var g = document.createElement('div');
                g.className = 'wa-glo wa-mio wa-provisorio';
                g.style.opacity = '.75';
                var tx = document.createElement('div');
                tx.className = 'wa-txt';
                tx.textContent = t;
                var pie = document.createElement('div');
                pie.className = 'wa-pie';
                pie.textContent = '🕓';
                g.appendChild(tx); g.appendChild(pie);
                chat.appendChild(g);
                bajar(chat);
                // Por si el envío falla y no vuelve a dibujarse: se quita solo.
                setTimeout(function () { if (g.parentNode) g.parentNode.removeChild(g); }, 15000);
            } catch (e) {}
        };

        // El botón Enviar (y en el teléfono es el único): mismo aviso.
        document.addEventListener('click', function (e) {
            if (e.target && e.target.closest && e.target.closest('.wa-enviar-fijo')) { window.waProvisorio(); window.waAlMandar(); }
        }, true);

        /*
         * Tomar nota de dónde estás cada vez que se desplaza la conversación.
         * Solo anota, no mueve nada. En captura porque "scroll" no burbujea.
         */
        document.addEventListener('scroll', function (e) {
            var t = e.target;
            if (!t || !t.classList || !t.classList.contains('wa-chat')) return;
            estabaAbajo = distancia(t) < CERCA;
        }, true);

        // Tu mano en el chat (rueda, dedo, barra): se anota la hora, y si
        // subís después de mandar, ya no se te baja al aparecer tu mensaje.
        ['wheel', 'touchstart', 'touchmove', 'pointerdown'].forEach(function (ev) {
            document.addEventListener(ev, function (e) {
                if (!e.target || !e.target.closest || !e.target.closest('.wa-chat')) return;
                tocadoEn = Date.now();
                if (ev === 'wheel' && e.deltaY < 0) mandadoEn = 0;
                if (ev === 'touchmove') mandadoEn = 0;
            }, { capture: true, passive: true });
        });

        function engancharFondo() {
            if (!window.Livewire || !window.Livewire.hook) return false;
            window.Livewire.hook('morphed', function () {
                setTimeout(function () { alFondo(false); }, 0);
            });
            return true;
        }

        if (!engancharFondo()) document.addEventListener('livewire:init', engancharFondo);

        // Las fotos cargan después y cambian el alto: hay que volver a bajar.
        document.addEventListener('load', function (e) {
            if (e.target && e.target.tagName === 'IMG' && e.target.closest('.wa-chat')) {
                alFondo(false);
            }
        }, true);

        setTimeout(function () { alFondo(true); }, 250);
    })();

    // ── El cuadro de escribir crece solo ─────────────────────────────────────
    (function () {
        // El último alto calculado. Se guarda para poder devolvérselo al
        // cuadro apenas Livewire lo redibuja, sin esperar a otro fotograma.
        var altoActual = 0;

        function medirYAplicar(caja) {
            if (!caja) return;

            var previo = caja.style.height;

            // Para poder achicar cuando se borra texto hay que soltar el alto
            // antes de medir. Se hace y se vuelve a poner en la misma vuelta,
            // sin devolverle el control al navegador: así no parpadea.
            caja.style.height = 'auto';
            var nuevo = caja.scrollHeight;
            caja.style.height = previo;

            if (!nuevo) return;

            altoActual = nuevo;
            caja.style.height = nuevo + 'px';
        }

        function elCuadro() {
            return document.querySelector('.wa-escribir');
        }

        // ↩ Responder: el cursor al final del cuadro de escribir, sin tener que
        // tocarlo. Se llama en el toque y otra vez cuando el servidor contesta
        // (la cita aparece arriba del cuadro y Livewire lo redibuja).
        // 😊 El selector de emojis (buscador en español, categorías, recientes).
        window.waEmojis = function () {
            return {
                abierto: false, cargando: false, fallo: false, q: '', grupo: 'rec', datos: null, recientes: [], _mover: null,
                tabs: [
                    { id: 'rec', icono: '🕘', nombre: 'Recientes' }, { id: 0, icono: '😀', nombre: 'Caritas' },
                    { id: 1, icono: '👋', nombre: 'Personas' }, { id: 3, icono: '🐶', nombre: 'Animales y naturaleza' },
                    { id: 4, icono: '🍔', nombre: 'Comida' }, { id: 5, icono: '✈️', nombre: 'Viajes y lugares' },
                    { id: 6, icono: '⚽', nombre: 'Actividades' }, { id: 7, icono: '💡', nombre: 'Objetos' },
                    { id: 8, icono: '❤️', nombre: 'Símbolos' }, { id: 9, icono: '🏳️', nombre: 'Banderas' },
                ],
                init() {
                    // Se cierra solo (clic afuera, Escape): soltar los avisos de mover.
                    this.$watch('abierto', v => { if (!v) this.soltar(); });
                },
                abrir() {
                    this.abierto = !this.abierto;
                    if (!this.abierto) return;
                    try { this.recientes = JSON.parse(localStorage.getItem('wa_emojis_recientes') || '[]'); } catch (e) { this.recientes = []; }
                    if (!this.recientes.length && this.grupo === 'rec') this.grupo = 0;
                    if (!this.datos && !this.cargando) {
                        this.cargando = true; this.fallo = false;
                        fetch('/js/emojis-es.json').then(r => r.json()).then(d => { this.datos = d.grupos; })
                            .catch(() => { this.fallo = true; })
                            .finally(() => { this.cargando = false; this.$nextTick(() => this.colocar()); });
                    }
                    this.$nextTick(() => {
                        this.colocar();
                        if (window.innerWidth > 900) this.$refs.buscar.focus();
                    });
                    // En el teléfono, al abrir o cerrar el teclado la pantalla
                    // cambia de alto: la caja se vuelve a poner sobre el botón.
                    if (!this._mover) {
                        this._mover = () => { if (this.abierto) this.colocar(); };
                        window.addEventListener('resize', this._mover);
                        if (window.visualViewport) {
                            window.visualViewport.addEventListener('resize', this._mover);
                            window.visualViewport.addEventListener('scroll', this._mover);
                        }
                    }
                },
                soltar() {
                    if (!this._mover) return;
                    window.removeEventListener('resize', this._mover);
                    if (window.visualViewport) {
                        window.visualViewport.removeEventListener('resize', this._mover);
                        window.visualViewport.removeEventListener('scroll', this._mover);
                    }
                    this._mover = null;
                },
                // Teléfono: caja fija, de lado a lado, justo encima del botón 😊
                // (si no cabe, la cuadrícula se achica). Computadora: como antes.
                colocar() {
                    const caja = this.$refs.caja, boton = this.$refs.boton;
                    if (!caja || !boton) return;
                    const grilla = caja.querySelector('.wa-emo-grilla');
                    if (window.innerWidth > 900) {
                        caja.classList.remove('fijo'); caja.style.top = '';
                        if (grilla) grilla.style.height = '';
                        return;
                    }
                    caja.classList.add('fijo');
                    if (grilla) grilla.style.height = '';
                    const r = boton.getBoundingClientRect();
                    const vv = window.visualViewport;
                    const techo = (vv ? vv.offsetTop : 0) + 6;
                    const libre = r.top - 8 - techo;
                    let alto = caja.offsetHeight;
                    if (grilla && alto > libre) {
                        grilla.style.height = Math.max(110, grilla.offsetHeight - (alto - libre)) + 'px';
                        alto = caja.offsetHeight;
                    }
                    caja.style.top = Math.max(techo, r.top - 8 - alto) + 'px';
                },
                limpiar(t) { return (t || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); },
                lista() {
                    if (this.q.trim()) {
                        if (!this.datos) return [];
                        const palabras = this.limpiar(this.q).split(/\s+/).filter(Boolean);
                        const out = [];
                        for (const g of this.datos) for (const [e, t] of g.e) {
                            if (palabras.every(p => t.includes(p))) { out.push(e); if (out.length >= 160) return out; }
                        }
                        return out;
                    }
                    if (this.grupo === 'rec') return this.recientes;
                    const g = (this.datos || []).find(x => x.id === this.grupo);
                    return g ? g.e.map(x => x[0]) : [];
                },
                titulo() {
                    if (this.q.trim()) return 'Resultados';
                    const t = this.tabs.find(x => x.id === this.grupo);
                    return t ? t.nombre : '';
                },
                poner(e) {
                    // En el teléfono no se enfoca el cuadro: si no, se abre el
                    // teclado a cada emoji y tapa la caja. Se pone igual donde
                    // estaba el cursor.
                    window.waPonerEmoji(e, window.innerWidth <= 900);
                    this.recientes = [e, ...this.recientes.filter(x => x !== e)].slice(0, 32);
                    try { localStorage.setItem('wa_emojis_recientes', JSON.stringify(this.recientes)); } catch (er) {}
                },
            };
        };

        // 😊 Emojis: se ponen donde estaba el cursor y se avisa a Livewire
        // (evento "input") para que el texto se mande completo.
        window.waPonerEmoji = function (emo, sinFoco) {
            var t = elCuadro();
            if (!t) return;
            var ini = t.selectionStart != null ? t.selectionStart : t.value.length;
            var fin = t.selectionEnd != null ? t.selectionEnd : t.value.length;
            t.value = t.value.slice(0, ini) + emo + t.value.slice(fin);
            var pos = ini + emo.length;
            t.dispatchEvent(new Event('input', { bubbles: true }));
            try {
                if (!sinFoco) t.focus({ preventScroll: true });
                t.setSelectionRange(pos, pos);
            } catch (e) {}
        };

        window.waEnfocar = function () {
            var t = elCuadro();
            if (!t) return;
            try {
                t.focus({ preventScroll: true });
                var n = t.value.length;
                t.setSelectionRange(n, n);
            } catch (e) {}
        };
        window.addEventListener('wa-enfocar', function () {
            setTimeout(window.waEnfocar, 60);
        });

        document.addEventListener('input', function (e) {
            if (e.target && e.target.classList.contains('wa-escribir')) medirYAplicar(e.target);
        });

        /*
         * Cada 3 segundos el chat se refresca y Livewire vuelve a dibujar el
         * cuadro desde el HTML del servidor, que no trae el alto. Si se espera
         * al siguiente fotograma para devolvérselo, se ve achicarse y crecer:
         * eso era el temblor.
         *
         * Por eso se hace sincrónico dentro del propio enganche de Livewire,
         * antes de que el navegador llegue a dibujar nada.
         */
        function engancharAlto() {
            if (!window.Livewire || !window.Livewire.hook) return false;

            window.Livewire.hook('morphed', function () {
                var caja = elCuadro();
                if (!caja) return;

                // Si el texto no cambió, se le devuelve el alto que ya tenía
                // sin volver a medir: medir es lo que produce el salto.
                if (altoActual && caja.value === ultimoTexto) {
                    caja.style.height = altoActual + 'px';
                    return;
                }

                ultimoTexto = caja.value;
                medirYAplicar(caja);
            });

            return true;
        }

        var ultimoTexto = null;

        if (!engancharAlto()) document.addEventListener('livewire:init', engancharAlto);

        setTimeout(function () {
            var caja = elCuadro();
            if (caja) { ultimoTexto = caja.value; medirYAplicar(caja); }
        }, 300);
    })();

    // ── El teclado del teléfono ──────────────────────────────────────────────
    // Android avisa del teclado achicando la "ventana visual", no la página.
    // Acá se escucha ese aviso y se le da al chat el alto que realmente queda,
    // para que el cuadro de escribir nunca quede debajo del teclado.
    (function () {
        // Filament ya escribe su propia etiqueta de viewport. Agregar otra no
        // sirve: el navegador se queda con la primera. Hay que modificar esa.
        var meta = document.querySelector('meta[name="viewport"]');
        if (meta && meta.content.indexOf('interactive-widget') === -1) {
            meta.setAttribute(
                'content',
                'width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content'
            );
        }

        var vv = window.visualViewport;
        if (!vv) return;

        var caja = document.querySelector('.wa');

        // Si el teclado ya estaba abierto en la vuelta anterior. Sirve para
        // hacer una sola vez lo que no debe repetirse en cada evento.
        var teclaAntes = false;

        /**
         * Cierra el hueco entre la barra gris y el panel, y devuelve dónde
         * queda el panel dentro de lo que se ve.
         *
         * Se MIDE en vez de suponerse. Los contenedores de Filament tienen sus
         * propios márgenes, cambian entre versiones y sus nombres de clase no
         * son promesa de nadie: intentar apagarlos uno por uno fue lo que dejó
         * esa franja negra arriba y abajo. Midiendo, da igual quién la ponga.
         */
        function pegarArriba() {
            // Se vuelve a buscar SIEMPRE, no se confía en la guardada.
            //
            // Acá estaba el problema de la franja al abrir un chat: el elemento
            // se guardaba una sola vez al cargar la página. Al abrir una
            // conversación, Livewire redibuja y puede reemplazarlo — y a partir
            // de ahí todas las correcciones se le aplicaban al elemento viejo,
            // que ya no está en la pantalla. En la lista se veía bien porque
            // ahí la corrección se había aplicado antes del reemplazo.
            caja = document.querySelector('.wa');

            if (!caja) return 0;

            // Se borra lo puesto antes para medir el hueco de verdad y no el
            // que quedó después de la última corrección.
            caja.style.marginTop = '';

            var arriba = caja.getBoundingClientRect().top;

            // Se mide contra el MENÚ, no contra la barra que lo contiene.
            // Si la barra tiene relleno de sobra debajo del menú, ese relleno
            // es parte del problema: midiendo la barra entera, ese espacio
            // queda del lado de "esto ya está ocupado" y nunca se cierra.
            var barra = document.querySelector('.fi-topbar nav')
                     || document.querySelector('.fi-topbar');

            var finBarra = barra ? barra.getBoundingClientRect().bottom : 0;

            var hueco = Math.round(arriba - finBarra);

            if (hueco > 0) {
                caja.style.marginTop = (-hueco) + 'px';
                return finBarra;
            }

            return arriba;
        }

        function ajustar() {
            if (!caja) caja = document.querySelector('.wa');

            if (window.innerWidth > 900) {
                document.documentElement.style.removeProperty('--wa-alto');
                document.documentElement.classList.remove('wa--teclado');
                teclaAntes = false;

                /*
                 * En la computadora también quedaba una franja negra entre el
                 * menú de arriba y el panel. Se cierra igual que en el
                 * teléfono: midiendo el hueco real y subiendo el panel, y
                 * dándole de alto exactamente lo que queda de pantalla, para
                 * que tampoco sobre nada abajo ni aparezca una barra de más.
                 */
                /*
                 * OJO: acá se mide contra la barra ENTERA (.fi-topbar), no
                 * contra el menú de adentro como en el teléfono. En la
                 * computadora la barra es más alta que su menú y queda fija
                 * arriba: midiendo el menú, el panel subía de más y la barra
                 * le tapaba la cabecera del chat (el número y las etiquetas).
                 */
                caja = document.querySelector('.wa');
                if (caja) {
                    // La página no tiene nada que desplazar: si se corrió (por
                    // ejemplo al cambiar de chat), la barra fija tapaba arriba.
                    if (window.scrollY > 0) { try { window.scrollTo(0, 0); } catch (e) {} }
                    caja.style.marginTop = '';
                    var barraPc = document.querySelector('.fi-topbar');
                    var finPc   = barraPc ? barraPc.getBoundingClientRect().bottom : 0;
                    var arribaPc = caja.getBoundingClientRect().top;
                    var huecoPc  = Math.round(arribaPc - finPc);
                    if (huecoPc > 0) {
                        caja.style.marginTop = (-huecoPc) + 'px';
                        arribaPc = finPc;
                    }
                    caja.style.height = Math.max(460, Math.round(window.innerHeight - Math.max(arribaPc, 0))) + 'px';
                }
                return;
            }

            // En el teléfono el alto lo maneja --wa-alto (CSS): se quita el de
            // la computadora por si se achicó la ventana.
            if (caja) caja.style.height = '';

            // ¿Está el teclado abierto?
            //
            // La medición sola no alcanza. La forma clásica es comparar la
            // ventana visual contra la de la página, pero a esta página le
            // pusimos "interactive-widget=resizes-content" en el viewport para
            // que el teclado no tape el cuadro de escribir — y con eso las DOS
            // se achican a la vez. La resta da casi cero y el teclado quedaba
            // sin detectar, justo en los teléfonos donde mejor funciona todo lo
            // demás.
            //
            // Lo que sí es infalible: si el cursor está adentro del cuadro de
            // escribir, el teclado está abierto. No hay caso en que no.
            var foco = document.activeElement;
            var escribiendo = !!(foco && foco.closest && foco.closest('.wa-abajo'));

            var teclado = escribiendo || (window.innerHeight - vv.height) > 120;

            // Con el teclado abierto el espacio es de verdad poco, y el CSS
            // necesita saberlo para achicar el cuadro de escribir y guardar
            // los botones en un solo renglón. Si no, entre el teclado y el
            // cuadro lleno no queda sitio para leer lo que dijo el cliente.
            document.documentElement.classList.toggle('wa--teclado', teclado);

            if (teclado) {
                // Acá había un lazo que hacía bailar la pantalla.
                //
                // El panel se clavaba con position:fixed y se le movía el
                // "top" al ritmo de vv.offsetTop, en cada evento. Pero mover un
                // elemento clavado cambia la altura de la página, la página se
                // desplaza, offsetTop cambia, y se lo volvía a mover. Ese ida y
                // vuelta es el sube y baja.
                //
                // Ahora el panel no se clava ni se le toca el top. Se le da el
                // alto de lo que se ve y se traba el desplazamiento de la
                // página: si no hay adónde moverse, no hay nada que rebote.
                // Una sola vez al abrirse, no en cada evento: si se llamara
                // siempre, volvería a pelear con el navegador.
                if (!teclaAntes) {
                    try { window.scrollTo(0, 0); } catch (e) {}
                }
            }

            // El alto sale de restar: lo que se ve, menos dónde empieza el
            // panel. Así no queda franja abajo aunque arriba cambie algo.
            var arriba = pegarArriba();
            var alto = Math.round(vv.height - arriba);

            document.documentElement.style.setProperty(
                '--wa-alto',
                Math.max(alto, 240) + 'px'
            );

            teclaAntes = teclado;
        }

        vv.addEventListener('resize', ajustar);
        vv.addEventListener('scroll', ajustar);
        window.addEventListener('resize', ajustar);
        document.addEventListener('livewire:navigated', ajustar);

        // El chat se refresca solo cada 3 segundos y Livewire vuelve a dibujar
        // el HTML del servidor, que no sabe nada de esta clase. Hay que
        // volver a ponerla después de cada refresco.
        function engancharLivewire() {
            if (!window.Livewire || !window.Livewire.hook) return false;

            window.Livewire.hook('morphed', function () {
                ajustar();

                // Y otra vez un instante después. Al abrir una conversación
                // cambia todo el lado derecho —cabecera, ficha del cliente,
                // globos— y el alto definitivo no está listo en el mismo
                // momento del redibujado. Sin esta segunda pasada, la medición
                // se hace sobre una pantalla a medio armar.
                setTimeout(ajustar, 60);
            });

            return true;
        }

        if (!engancharLivewire()) {
            document.addEventListener('livewire:init', engancharLivewire);
        }
        window.addEventListener('orientationchange', function () { setTimeout(ajustar, 250); });
        ajustar();

        // Al tocar el cuadro de texto, el teclado tarda un momento en abrirse:
        // recién después tiene sentido acomodar la vista.
        document.addEventListener('focusin', function (e) {
            if (!e.target.closest || !e.target.closest('.wa-abajo')) return;

            setTimeout(function () {
                ajustar();
                e.target.scrollIntoView({ block: 'nearest' });

                // Y que el último mensaje quede justo encima del teclado, no
                // perdido arriba: es el que uno está contestando.
                var chat = document.querySelector('.wa-chat');
                if (chat) chat.scrollTop = chat.scrollHeight;
            }, 320);
        });

        // Y al salir del cuadro hay que devolver todo a su lugar, si no la
        // pantalla se queda encogida con el teclado ya cerrado.
        document.addEventListener('focusout', function (e) {
            if (!e.target.closest || !e.target.closest('.wa-abajo')) return;

            // Un rato de gracia: al tocar "Enviar" el foco sale del cuadro por
            // un instante y vuelve. Sin esta espera, la pantalla pega un salto.
            setTimeout(ajustar, 250);
        });
    })();

    /*
     * Tocar la conversación suelta el cuadro de escribir.
     *
     * Con eso se cierra el teclado y el cuadro se encoge a un renglón, que es
     * lo que uno quiere cuando deja de escribir y se pone a leer. Volver a
     * tocar el cuadro lo estira a tres. El CSS hace el resto: acá solo se
     * quita el cursor de donde estaba.
     *
     * No se suelta si el toque fue sobre algo que hace falta usar —un botón,
     * un enlace, el reproductor de un audio—: ahí el toque tiene su propio
     * trabajo y quitarle el foco al cuadro estorbaría.
     */
    (function () {
        function soltarTeclado(e) {
            if (window.innerWidth > 900) return;

            var t = e.target;
            if (!t || !t.closest) return;

            // Se suelta al tocar CUALQUIER cosa que no sea la zona de escribir.
            // Antes solo miraba .wa-chat, y por eso tocar la cabecera, una
            // etiqueta o el espacio entre globos no cerraba el teclado.
            if (t.closest('.wa-abajo')) return;

            // Salvo lo que tiene trabajo propio: un botón, un enlace, el
            // reproductor de un audio. Ahí cerrar el teclado estorbaría.
            if (t.closest('button, a, audio, input, textarea, select, label')) return;

            var foco = document.activeElement;
            if (foco && foco.blur && foco.closest && foco.closest('.wa-abajo')) {
                foco.blur();
            }
        }

        // Los dos eventos: pointerdown no llega en todos los Android cuando el
        // gesto empieza como desplazamiento, y touchstart sí.
        document.addEventListener('pointerdown', soltarTeclado, true);
        document.addEventListener('touchstart', soltarTeclado, { capture: true, passive: true });

        // Acá había un tercer manejador que soltaba el teclado al desplazar la
        // conversación. Se quitó porque impedía abrirlo: al enfocar el cuadro,
        // el panel baja el chat al último mensaje, ese desplazamiento es del
        // programa y no del dedo, y el manejador lo tomaba como que el usuario
        // se había puesto a leer. Resultado: el teclado se cerraba en el mismo
        // instante en que se abría.
        //
        // No hay forma confiable de distinguir un desplazamiento del dedo de
        // uno hecho por código, así que no vuelve. Tocar fuera del cuadro
        // alcanza.
    })();

    /*
     * Copia el texto de un globo al portapapeles.
     *
     * Va por dos caminos porque el bueno (navigator.clipboard) solo existe en
     * páginas seguras y en navegadores nuevos. El viejo, con un campo escondido
     * y execCommand, funciona en cualquier Android por antiguo que sea.
     *
     * El botón contesta con un ✓ un segundo: sin eso uno no sabe si copió, y
     * termina tocándolo tres veces.
     */
    /*
     * El botón de ATRÁS del teléfono.
     *
     * Abrir un chat no cambia de página: es la misma pantalla, que muestra
     * otra parte. Entonces el navegador no sabía que había un "paso" que
     * deshacer, y el atrás del teléfono hacía lo único que conocía: salir del
     * panel, a la pantalla anterior.
     *
     * Acá se le avisa al navegador que abrir un chat ES un paso: se anota una
     * entrada en su historial. Cuando tocás atrás, el navegador la saca, nos
     * avisa, y en vez de irse de la página se cierra lo que esté arriba:
     *
     *   1. la ventana del catálogo, si está abierta;
     *   2. la pestaña de la orden de envío, volviendo al chat;
     *   3. el chat, volviendo a la lista.
     *
     * Recién con la lista a la vista, atrás sale del panel como siempre.
     * Solo en el teléfono: en la computadora la lista y el chat se ven juntos,
     * no hay nada que cerrar.
     */
    (function () {
        var empujado = false;   // si hay una entrada nuestra en el historial
        var ignorar  = 0;       // "atrás" provocados por nosotros, no por vos

        function esTelefono()  { return window.innerWidth <= 900; }
        function chatAbierto() { return !! document.querySelector('.wa.wa--abierta'); }

        function componente() {
            var el = document.querySelector('.wa');
            el = el && el.closest('[wire\\:id]');
            if (! el || ! window.Livewire) return null;
            return window.Livewire.find(el.getAttribute('wire:id'));
        }

        function empujar() {
            if (empujado) return;
            try { history.pushState({ waChat: true }, ''); empujado = true; } catch (e) {}
        }

        // Después de cada redibujado: si se abrió un chat, se anota el paso;
        // si se cerró con la flecha de la pantalla, se saca el paso que había,
        // para que el historial no quede con un "atrás" de más.
        function revisar() {
            if (! esTelefono()) return;

            if (chatAbierto()) {
                empujar();
            } else if (empujado) {
                empujado = false;
                ignorar++;
                history.back();
            }
        }

        window.addEventListener('popstate', function () {
            if (ignorar > 0) { ignorar--; return; }
            if (! empujado) return;   // atrás normal, con la lista a la vista

            empujado = false;

            var c = componente();
            if (! c) return;

            // Lo de más arriba se cierra primero, y el chat sigue abierto:
            // por eso se vuelve a anotar el paso, para el próximo atrás.
            if (document.querySelector('.wa-modal-fondo')) {
                c.catalogoAbierto ? c.cerrarCatalogo() : c.cerrarFotos();
                empujar();
                return;
            }

            if (c.pestana === 'pedido') {
                c.verPestana('chat');
                empujar();
                return;
            }

            c.cerrarChat();
        });

        function enganchar() {
            if (! window.Livewire || ! window.Livewire.hook) return false;
            window.Livewire.hook('morphed', function () { setTimeout(revisar, 0); });
            return true;
        }

        if (! enganchar()) document.addEventListener('livewire:init', enganchar);

        // Por si se entró con un chat ya abierto (el enlace de un aviso).
        setTimeout(revisar, 500);
    })();

    function waCopiar(boton) {
        var texto = boton.getAttribute('data-copiar') || '';
        if (!texto) return;

        function avisar(bien) {
            var antes = boton.textContent;
            boton.textContent = bien ? '✓' : '✕';
            boton.style.opacity = '1';
            setTimeout(function () {
                boton.textContent = antes;
                boton.style.opacity = '';
            }, 1000);
        }

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(texto)
                .then(function () { avisar(true); })
                .catch(function () { avisar(alaAntigua(texto)); });
            return;
        }

        avisar(alaAntigua(texto));
    }

    function alaAntigua(texto) {
        try {
            var campo = document.createElement('textarea');
            campo.value = texto;
            // Fuera de la vista pero dentro de la página: si estuviera en
            // display:none no se puede seleccionar, y sin selección no copia.
            campo.setAttribute('readonly', '');
            campo.style.position = 'fixed';
            campo.style.top = '-1000px';
            campo.style.opacity = '0';
            document.body.appendChild(campo);

            campo.select();
            campo.setSelectionRange(0, texto.length);

            var salio = document.execCommand('copy');
            document.body.removeChild(campo);

            return salio;
        } catch (e) {
            return false;
        }
    }

</script>

<script>
    /* ☰ en el teléfono: el cajón con la lista de chats. Se cierra al elegir un
       chat (no al tocar el buscador, las pestañas o el chinche de fijar). */
    (function () {
        if (window.__bcCajon) return;
        window.__bcCajon = true;

        function medirArriba() {
            var t = document.querySelector('.fi-topbar');
            if (t) document.documentElement.style.setProperty('--bc-top', Math.round(t.getBoundingClientRect().bottom) + 'px');
        }
        window.addEventListener('resize', medirArriba);
        document.addEventListener('livewire:navigated', medirArriba);
        medirArriba();

        document.addEventListener('click', function (e) {
            if (! document.documentElement.classList.contains('wa--cajon')) return;
            if (e.target.closest && e.target.closest('.wa-item')) {
                document.documentElement.classList.remove('wa--cajon');
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') document.documentElement.classList.remove('wa--cajon');
        });
    })();
</script>

<script>
    /* Manda el catálogo de a un mensaje por vez y mueve la barra. Desde el
       botón "Mandar" del catálogo (sin talla ni ids) o desde la barra "/"
       (con la talla y las presentaciones elegidas). */
    (function () {
        var ocupado = false;
        function avisar(d) { window.dispatchEvent(new CustomEvent('wa-prog', { detail: d })); }

        window.waMandarCatalogo = async function (wire, talla, ids) {
            if (ocupado || !wire) return;
            ocupado = true;
            try {
                var r = await wire.catalogoPreparar(talla === undefined ? null : talla, ids === undefined ? null : ids);
                if (!r || !r.pasos || !r.pasos.length) return;

                var t = r.pasos.length, h = 0, mal = 0, sinFoto = 0;
                avisar({ on: true, fin: false, h: 0, t: t, mal: 0, det: 'Preparando…' });
                if (window.waAlMandar) window.waAlMandar();

                for (var i = 0; i < t; i++) {
                    var p = r.pasos[i];
                    avisar({ det: (i + 1) + '. ' + p.nombre });
                    try {
                        var x = await wire.catalogoPaso(r.conv, p.id, p.uso);
                        if (!x || !x.ok) mal++;
                        if (x && x.sinFoto) sinFoto++;
                    } catch (e) {
                        mal++;
                    }
                    h++;
                    avisar({ h: h, mal: mal });
                }

                avisar({ fin: true, det: mal ? (mal + ' no salieron: mirá el chat') : 'Listo' });
                await wire.catalogoTerminar(t - mal, mal, sinFoto, r.talla || '');
                if (window.waAlMandar) window.waAlMandar();
                setTimeout(function () { avisar({ on: false }); }, 1800);
            } catch (e) {
                avisar({ on: false });
            } finally {
                ocupado = false;
            }
        };
    })();
</script>

<script>
    /* ⚡ Fase 2: la lista de chats que no cambió no se vuelve a dibujar.
       Si el servidor la manda vacía con data-igual, se deja la que ya está
       (con su scroll). Y el chat abierto se marca acá, al instante, porque en
       ese caso la lista no viene del servidor. */
    (function () {
        if (window.__waListaIgual) return;
        window.__waListaIgual = true;

        function marcarAbierta(id) {
            var lista = document.querySelector('.wa-lista');
            if (!lista) return;
            lista.querySelectorAll('.wa-item.on').forEach(function (el) {
                if (el.getAttribute('wire:key') !== 'conv-' + id) el.classList.remove('on');
            });
            if (id) {
                var it = lista.querySelector('[wire\\:key="conv-' + id + '"]');
                if (it) it.classList.add('on');
            }
        }

        // Al tocar un chat: se marca ya, sin esperar al servidor.
        document.addEventListener('click', function (e) {
            var it = e.target && e.target.closest ? e.target.closest('.wa-lista .wa-item') : null;
            if (!it) return;
            if (e.target.closest('.wa-clavo, .wa-leido, .wa-cal-listo, .wa-selchk')) return;
            if (document.querySelector('.wa-lista .wa-selchk')) return;   // modo "marcar leídos": no abre
            var k = (it.getAttribute('wire:key') || '').replace('conv-', '');
            if (k) marcarAbierta(k);
        }, true);

        function enganchar() {
            if (!window.Livewire || !window.Livewire.hook) return false;
            window.Livewire.hook('morph.updating', function (p) {
                var el = p.el, to = p.toEl;
                if (!el || !el.classList || !el.classList.contains('wa-lista')) return;
                if (to && to.hasAttribute && to.hasAttribute('data-igual')) p.skipChildren();
            });
            window.Livewire.hook('morphed', function () {
                var wa = document.querySelector('.wa[data-abierta]');
                if (wa) marcarAbierta(wa.getAttribute('data-abierta'));
            });
            // Le avisa al servidor que este navegador ya sabe quedarse con la
            // lista: hasta que no lo dice, el servidor la manda siempre entera.
            window.Livewire.hook('component.init', function (p) {
                var c = p && p.component;
                if (c && c.name === 'app.filament.pages.whatsapp' && c.$wire) c.$wire.listaParcialOk = true;
            });
            return true;
        }
        if (!enganchar()) document.addEventListener('livewire:init', enganchar);
    })();
</script>

@if(\App\Services\PushEnVivo::activo())
{{-- ⚡ En vivo con Pusher: cuando entra o sale un mensaje, Pusher avisa y el
     panel se actualiza al instante. La revisión cada 30 s queda de respaldo
     (y para las alertas 🔥, la cola sola y los pedidos con fecha). --}}
<script src="https://js.pusher.com/8.2.0/pusher.min.js"></script>
<script>
    (function () {
        if (window.waPusher || typeof Pusher === 'undefined') return;
        var token = document.querySelector('meta[name="csrf-token"]');
        window.waPusher = new Pusher(@js(\App\Services\PushEnVivo::clave()), {
            cluster: @js(\App\Services\PushEnVivo::cluster()),
            channelAuthorization: {
                endpoint: @js(route('chat.pushauth')),
                headers: { 'X-CSRF-TOKEN': token ? token.content : '' }
            }
        });
        var espera = null;
        function refrescar() {
            // Varios avisos seguidos (un catálogo son 6 mensajes) = una sola actualización.
            clearTimeout(espera);
            espera = setTimeout(function () {
                var raiz = document.querySelector('.wa[wire\\:poll\\.30s]');
                var comp = raiz ? raiz.closest('[wire\\:id]') : null;
                if (comp && window.Livewire) {
                    var c = window.Livewire.find(comp.getAttribute('wire:id'));
                    if (c) c.call('latir');
                }
            }, 350);
        }
        window.waPusher.subscribe(@js(\App\Services\PushEnVivo::CANAL)).bind('mensaje', refrescar);
    })();
</script>
@endif
