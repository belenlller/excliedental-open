<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-6">
      <!-- Mensajes de éxito / error -->
      <div
        v-if="successMessage"
        class="flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700 cr-rise"
        role="status"
      >
        <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ successMessage }}</span>
      </div>
      <div
        v-if="errorMessage"
        class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700 cr-rise"
        role="alert"
      >
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ errorMessage }}</span>
      </div>

      <!-- Encabezado -->
      <div>
        <h1 class="text-xl font-semibold text-foreground">Catálogos y Configuración</h1>
        <p class="mt-1 text-sm text-muted-foreground">
          Servicios, convenios, dependencias, usuarios y PINs de cobro.
        </p>
      </div>

      <Tabs v-model="activeTab" class="cr-rise">
        <TabsList>
          <TabsTrigger value="services">
            <Stethoscope class="h-4 w-4" />
            Catálogo de Servicios
          </TabsTrigger>
          <TabsTrigger value="payers">
            <Handshake class="h-4 w-4" />
            Convenios y Dependencias
          </TabsTrigger>
          <TabsTrigger value="branches">
            <Building2 class="h-4 w-4" />
            Unidades
          </TabsTrigger>
          <TabsTrigger value="equipment">
            <MonitorSpeaker class="h-4 w-4" />
            Equipos y Salas
          </TabsTrigger>
          <TabsTrigger value="doctors">
            <Stethoscope class="h-4 w-4" />
            Médicos tratantes
          </TabsTrigger>
          <TabsTrigger v-if="quirofanoEnabled" value="rooms">
            <Scissors class="h-4 w-4" />
            Quirófanos
          </TabsTrigger>
          <TabsTrigger v-if="quirofanoEnabled" value="surgeons">
            <Stethoscope class="h-4 w-4" />
            Cirujanos
          </TabsTrigger>
          <TabsTrigger v-if="quirofanoEnabled" value="anesthesiologists">
            <Syringe class="h-4 w-4" />
            Anestesiólogos
          </TabsTrigger>
          <TabsTrigger v-if="quirofanoEnabled" value="nurses">
            <HeartPulse class="h-4 w-4" />
            Enfermería
          </TabsTrigger>
          <!-- Usuarios se gestionan ahora en Configuración → Usuarios y permisos. -->
        </TabsList>

        <!-- 1. SERVICIOS -->
        <TabsContent value="services" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchService" class="pl-9" placeholder="Buscar servicio..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openServiceModal()">
              <Plus class="h-4 w-4" />
              Nuevo Servicio
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead class="w-10"></TableHead>
                  <TableHead>Servicio / Estudio</TableHead>
                  <TableHead class="text-center">Modalidad</TableHead>
                  <TableHead class="text-center">Interpretable</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Precio General (s/IVA)</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <template v-for="service in filteredServices" :key="service.id">
                  <TableRow :class="expandedServices[service.id] ? 'bg-muted/40' : ''">
                    <TableCell class="text-center">
                      <Button
                        variant="ghost"
                        size="icon"
                        class="h-7 w-7"
                        :title="expandedServices[service.id] ? 'Ocultar tarifario' : 'Ver tarifario por convenio'"
                        @click="toggleService(service.id)"
                      >
                        <ChevronDown v-if="expandedServices[service.id]" class="h-4 w-4" />
                        <ChevronRight v-else class="h-4 w-4" />
                      </Button>
                    </TableCell>
                    <TableCell class="font-medium text-foreground">{{ service.name }}</TableCell>
                    <TableCell class="text-center">
                      <Badge tone="teal">{{ service.modality?.name }}</Badge>
                    </TableCell>
                    <TableCell class="text-center">
                      <span class="inline-flex items-center justify-center">
                        <CheckCircle2 v-if="service.is_interpretable" class="h-4 w-4 text-emerald-600" />
                        <MinusCircle v-else class="h-4 w-4 text-[var(--text-subtle)]" />
                      </span>
                    </TableCell>
                    <TableCell class="text-center">
                      <Badge :tone="service.active ? 'emerald' : 'rose'">
                        {{ service.active ? 'Activo' : 'Inactivo' }}
                      </Badge>
                    </TableCell>
                    <TableCell class="text-right font-mono font-semibold text-foreground tabular-nums">
                      ${{ formatMoney(generalPrice(service.id)) }}
                    </TableCell>
                    <TableCell class="text-right">
                      <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar servicio" @click="openServiceModal(service)">
                        <Pencil class="h-4 w-4" />
                      </Button>
                    </TableCell>
                  </TableRow>

                  <!-- Tarifario multi-convenio expandible -->
                  <TableRow v-if="expandedServices[service.id]" class="hover:bg-transparent bg-muted/40">
                    <TableCell></TableCell>
                    <TableCell colspan="6" class="py-3">
                      <div class="mb-2 text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">
                        Tarifario por convenio (precios s/IVA)
                      </div>
                      <div
                        v-if="payerPrices(service.id).length"
                        class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3"
                      >
                        <div
                          v-for="row in payerPrices(service.id)"
                          :key="row.payerId"
                          class="flex items-center justify-between rounded-md border border-border bg-card px-3 py-1.5"
                        >
                          <span class="text-sm text-muted-foreground">{{ row.payerName }}</span>
                          <span class="font-mono text-sm font-semibold text-foreground tabular-nums">
                            ${{ formatMoney(row.price) }}
                          </span>
                        </div>
                      </div>
                      <div v-else class="text-sm italic text-muted-foreground">
                        Sin precios por convenio registrados para este servicio.
                      </div>
                    </TableCell>
                  </TableRow>
                </template>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2. CONVENIOS Y DEPENDENCIAS -->
        <TabsContent value="payers" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchPayer" class="pl-9" placeholder="Buscar dependencia..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openPayerModal()">
              <Plus class="h-4 w-4" />
              Nueva Dependencia
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Dependencia o Aseguradora</TableHead>
                  <TableHead>Tipo de paciente</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="payer in filteredPayers" :key="payer.id">
                  <TableCell class="font-medium text-foreground">{{ payer.name }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ payerCategoryLabel(payer.category) }}</TableCell>
                  <TableCell class="text-center">
                    <Badge :tone="payer.active ? 'emerald' : 'rose'">
                      {{ payer.active ? 'Activo' : 'Inactivo' }}
                    </Badge>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar dependencia" @click="openPayerModal(payer)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.4 UNIDADES (unidades / departamentos) -->
        <TabsContent value="branches" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchBranch" class="pl-9" placeholder="Buscar unidad..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openBranchModal()">
              <Plus class="h-4 w-4" />
              Nueva Unidad
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Unidad</TableHead>
                  <TableHead>Dirección</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="b in filteredBranches" :key="b.id">
                  <TableCell class="font-medium text-foreground">{{ b.name }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ b.address || '—' }}</TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar unidad" @click="openBranchModal(b)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                    <Button v-if="canDelete" variant="ghost" size="icon" class="h-8 w-8 text-destructive" title="Eliminar unidad" @click="deleteBranch(b)">
                      <Trash2 class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!filteredBranches.length">
                  <TableCell colspan="3" class="py-6 text-center text-sm text-muted-foreground">
                    No hay unidades registradas. Agregue la primera con "Nueva Unidad".
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.5 EQUIPOS Y SALAS (recursos de la agenda) -->
        <TabsContent value="equipment" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchEquipment" class="pl-9" placeholder="Buscar equipo o sala..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openEquipmentModal()">
              <Plus class="h-4 w-4" />
              Nuevo Equipo / Sala
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Equipo / Sala</TableHead>
                  <TableHead>Código</TableHead>
                  <TableHead>Modalidad</TableHead>
                  <TableHead>Unidad</TableHead>
                  <TableHead class="text-center">Capacidad</TableHead>
                  <TableHead class="text-center">Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="eq in filteredEquipment" :key="eq.id">
                  <TableCell class="font-medium text-foreground">{{ eq.name }}</TableCell>
                  <TableCell class="font-mono text-xs text-muted-foreground">{{ eq.code || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ eq.modality?.name || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ eq.branch?.name || '—' }}</TableCell>
                  <TableCell class="text-center font-mono tabular-nums">{{ eq.capacity ?? 1 }}</TableCell>
                  <TableCell class="text-center">
                    <Badge :tone="eq.active ? 'emerald' : 'rose'">
                      {{ eq.active ? 'Activo' : 'Inactivo' }}
                    </Badge>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar equipo" @click="openEquipmentModal(eq)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!filteredEquipment.length">
                  <TableCell colspan="7" class="py-6 text-center text-sm text-muted-foreground">
                    No hay equipos registrados. Agregue el primero con "Nuevo Equipo / Sala".
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- MÉDICOS TRATANTES (catálogo Doctor + firma autógrafa) -->
        <TabsContent value="doctors" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchDoctor" class="pl-9" placeholder="Buscar médico..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openDoctorModal()"><Plus class="h-4 w-4" /> Nuevo Médico</Button>
          </div>
          <Card class="overflow-hidden">
            <Table>
              <TableHeader><TableRow class="hover:bg-transparent">
                <TableHead>Nombre</TableHead><TableHead>Cédula</TableHead><TableHead>Especialidad</TableHead>
                <TableHead>Firma</TableHead><TableHead>Estado</TableHead><TableHead class="text-right">Acciones</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="d in filteredDoctors" :key="d.id">
                  <TableCell class="font-medium text-foreground">{{ d.name }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ d.professional_id || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ d.specialty || '—' }}</TableCell>
                  <TableCell><Badge :variant="d.signature_path ? 'success' : 'secondary'">{{ d.signature_path ? 'Cargada' : 'Sin firma' }}</Badge></TableCell>
                  <TableCell><Badge :variant="d.active ? 'success' : 'secondary'">{{ d.active ? 'Activo' : 'Inactivo' }}</Badge></TableCell>
                  <TableCell class="text-right"><Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" @click="openDoctorModal(d)"><Pencil class="h-4 w-4" /></Button></TableCell>
                </TableRow>
                <TableRow v-if="!filteredDoctors.length"><TableCell colspan="6" class="py-6 text-center text-sm text-muted-foreground">No hay médicos tratantes registrados.</TableCell></TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 3. USUARIOS Y SEGURIDAD -->
        <!-- 2.6 QUIRÓFANOS (recurso de la AgendaQX) -->
        <TabsContent v-if="quirofanoEnabled" value="rooms" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchRoom" class="pl-9" placeholder="Buscar quirófano..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openRoomModal()">
              <Plus class="h-4 w-4" />
              Nuevo Quirófano
            </Button>
          </div>

          <Card class="overflow-hidden">
            <Table>
              <TableHeader>
                <TableRow class="hover:bg-transparent">
                  <TableHead>Quirófano</TableHead>
                  <TableHead>Código</TableHead>
                  <TableHead>Unidad</TableHead>
                  <TableHead>Estado</TableHead>
                  <TableHead class="text-right">Acciones</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="r in filteredRooms" :key="r.id">
                  <TableCell class="font-medium text-foreground">
                    <span class="inline-flex items-center gap-2">
                      <span v-if="r.color" class="inline-block h-3 w-3 rounded-full border border-border" :style="{ background: r.color }"></span>
                      {{ r.name }}
                    </span>
                  </TableCell>
                  <TableCell class="text-muted-foreground">{{ r.code || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ r.branch?.name || '—' }}</TableCell>
                  <TableCell>
                    <Badge :variant="r.active ? 'success' : 'secondary'">{{ r.active ? 'Activo' : 'Inactivo' }}</Badge>
                  </TableCell>
                  <TableCell class="text-right">
                    <Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" title="Editar quirófano" @click="openRoomModal(r)">
                      <Pencil class="h-4 w-4" />
                    </Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!filteredRooms.length">
                  <TableCell colspan="5" class="py-6 text-center text-sm text-muted-foreground">
                    No hay quirófanos registrados. Agregue el primero con "Nuevo Quirófano".
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <!-- 2.7 PERSONAL QUIRÚRGICO: catálogos SEPARADOS (cirujanos / anestesiólogos / enfermería) -->
        <TabsContent v-if="quirofanoEnabled" value="surgeons" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchStaff" class="pl-9" placeholder="Buscar cirujano..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openStaffModal('surgeon')"><Plus class="h-4 w-4" /> Nuevo Cirujano</Button>
          </div>
          <Card class="overflow-hidden">
            <Table>
              <TableHeader><TableRow class="hover:bg-transparent">
                <TableHead>Nombre</TableHead><TableHead>Cédula</TableHead><TableHead>Especialidad</TableHead>
                <TableHead>Unidad</TableHead><TableHead>Usuario</TableHead><TableHead>Estado</TableHead><TableHead class="text-right">Acciones</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="s in filteredSurgeons" :key="s.id">
                  <TableCell class="font-medium text-foreground">{{ s.name }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.professional_id || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.specialty || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.branch?.name || 'Todas' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.user?.name || '—' }}</TableCell>
                  <TableCell><Badge :variant="s.active ? 'success' : 'secondary'">{{ s.active ? 'Activo' : 'Inactivo' }}</Badge></TableCell>
                  <TableCell class="text-right"><Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" @click="openStaffModal('surgeon', s)"><Pencil class="h-4 w-4" /></Button></TableCell>
                </TableRow>
                <TableRow v-if="!filteredSurgeons.length"><TableCell colspan="7" class="py-6 text-center text-sm text-muted-foreground">No hay cirujanos registrados.</TableCell></TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <TabsContent v-if="quirofanoEnabled" value="anesthesiologists" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchStaff" class="pl-9" placeholder="Buscar anestesiólogo..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openStaffModal('anesthesiologist')"><Plus class="h-4 w-4" /> Nuevo Anestesiólogo</Button>
          </div>
          <Card class="overflow-hidden">
            <Table>
              <TableHeader><TableRow class="hover:bg-transparent">
                <TableHead>Nombre</TableHead><TableHead>Cédula</TableHead><TableHead>Especialidad</TableHead>
                <TableHead>Unidad</TableHead><TableHead>Usuario</TableHead><TableHead>Estado</TableHead><TableHead class="text-right">Acciones</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="s in filteredAnesthesiologists" :key="s.id">
                  <TableCell class="font-medium text-foreground">{{ s.name }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.professional_id || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.specialty || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.branch?.name || 'Todas' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.user?.name || '—' }}</TableCell>
                  <TableCell><Badge :variant="s.active ? 'success' : 'secondary'">{{ s.active ? 'Activo' : 'Inactivo' }}</Badge></TableCell>
                  <TableCell class="text-right"><Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" @click="openStaffModal('anesthesiologist', s)"><Pencil class="h-4 w-4" /></Button></TableCell>
                </TableRow>
                <TableRow v-if="!filteredAnesthesiologists.length"><TableCell colspan="7" class="py-6 text-center text-sm text-muted-foreground">No hay anestesiólogos registrados.</TableCell></TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

        <TabsContent v-if="quirofanoEnabled" value="nurses" class="space-y-4">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="relative w-full sm:max-w-xs">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input v-model="searchStaff" class="pl-9" placeholder="Buscar enfermera/o..." />
            </div>
            <Button v-if="canCreate" variant="primary" @click="openStaffModal('nurse')"><Plus class="h-4 w-4" /> Nueva Enfermera/o</Button>
          </div>
          <Card class="overflow-hidden">
            <Table>
              <TableHeader><TableRow class="hover:bg-transparent">
                <TableHead>Nombre</TableHead><TableHead>Cédula</TableHead><TableHead>Especialidad</TableHead>
                <TableHead>Unidad</TableHead><TableHead>Usuario</TableHead><TableHead>Estado</TableHead><TableHead class="text-right">Acciones</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="s in filteredNurses" :key="s.id">
                  <TableCell class="font-medium text-foreground">{{ s.name }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.professional_id || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.specialty || '—' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.branch?.name || 'Todas' }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ s.user?.name || '—' }}</TableCell>
                  <TableCell><Badge :variant="s.active ? 'success' : 'secondary'">{{ s.active ? 'Activo' : 'Inactivo' }}</Badge></TableCell>
                  <TableCell class="text-right"><Button v-if="canEdit" variant="ghost" size="icon" class="h-8 w-8" @click="openStaffModal('nurse', s)"><Pencil class="h-4 w-4" /></Button></TableCell>
                </TableRow>
                <TableRow v-if="!filteredNurses.length"><TableCell colspan="7" class="py-6 text-center text-sm text-muted-foreground">No hay enfermería registrada.</TableCell></TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>

      </Tabs>
    </div>

    <!-- DIÁLOGO: SERVICIO -->
    <Dialog
      v-model:open="serviceModal"
      variant="modal"
      :title="serviceForm.id ? 'Editar Servicio' : 'Nuevo Servicio'"
      content-class="max-w-2xl"
    >
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ serviceForm.id ? 'Editar Servicio' : 'Nuevo Servicio' }}
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">Datos del estudio y tarifario por convenio.</p>
          </div>

          <div class="flex-1 overflow-y-auto px-6 py-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <div class="space-y-1.5 sm:col-span-2">
                <Label>Nombre del Estudio</Label>
                <Input v-model="serviceForm.name" />
              </div>
              <div class="space-y-1.5">
                <Label>Modalidad</Label>
                <Select v-model="serviceForm.modality_id">
                  <option v-for="m in modalities" :key="m.id" :value="m.id">{{ m.name }}</option>
                </Select>
              </div>

              <label class="flex items-center gap-2 sm:col-span-3">
                <input
                  v-model="serviceForm.is_interpretable"
                  type="checkbox"
                  class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                />
                <span class="text-sm text-foreground">¿Requiere Interpretación?</span>
              </label>
              <label class="flex items-center gap-2 sm:col-span-3">
                <input
                  v-model="serviceForm.active"
                  type="checkbox"
                  class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                />
                <span class="text-sm text-foreground">Estudio Activo</span>
              </label>
            </div>

            <div class="mt-6">
              <h3 class="mb-3 text-sm font-semibold text-foreground">Precios por Dependencia / Convenio (s/IVA — el IVA 16% se calcula al cobrar)</h3>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <div v-for="payer in payers" :key="payer.id" class="space-y-1.5">
                  <Label>{{ payer.name }}</Label>
                  <div class="relative">
                    <span class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted-foreground">$</span>
                    <Input
                      v-model="serviceForm.prices[payer.id]"
                      type="number"
                      step="0.01"
                      class="pl-6 font-mono tabular-nums"
                    />
                  </div>
                </div>
              </div>
            </div>

            <!-- BOM de insumos (material necesario + cantidad por servicio) -->
            <div class="mt-6">
              <h3 class="mb-3 text-sm font-semibold text-foreground">Material necesario (insumos que consume este servicio)</h3>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-12">
                <div class="space-y-1.5 sm:col-span-7">
                  <Label>Insumo / Material</Label>
                  <Select v-model="bomDraft.material_id">
                    <option :value="null">Seleccione un insumo…</option>
                    <option v-for="m in materials" :key="m.id" :value="m.id">{{ m.name }}</option>
                  </Select>
                </div>
                <div class="space-y-1.5 sm:col-span-3">
                  <Label>Cantidad</Label>
                  <Input v-model.number="bomDraft.quantity" type="number" step="0.01" min="0.01" class="font-mono tabular-nums" />
                </div>
                <div class="flex items-end sm:col-span-2">
                  <Button type="button" variant="secondary" class="w-full" @click="addBomItem">Agregar</Button>
                </div>
              </div>
              <div v-if="serviceForm.materials.length" class="mt-3 space-y-1.5">
                <div
                  v-for="(item, idx) in serviceForm.materials"
                  :key="item.material_id"
                  class="flex items-center justify-between gap-2 rounded-md border border-border bg-muted/40 px-3 py-1.5 text-sm"
                >
                  <span class="text-foreground">{{ materialName(item.material_id) }}</span>
                  <span class="flex items-center gap-3">
                    <span class="font-mono text-xs tabular-nums text-muted-foreground">× {{ item.quantity }}</span>
                    <button type="button" class="rounded p-0.5 text-muted-foreground hover:bg-muted hover:text-rose-600" @click="serviceForm.materials.splice(idx, 1)" aria-label="Quitar">✕</button>
                  </span>
                </div>
              </div>
              <p v-else class="mt-2 text-xs text-muted-foreground">Sin insumos asignados. El tab de insumos del procedimiento se pre-llenará con esta lista.</p>
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveService">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: DEPENDENCIA -->
    <Dialog
      v-model:open="payerModal"
      variant="modal"
      :title="payerForm.id ? 'Editar Dependencia' : 'Nueva Dependencia'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ payerForm.id ? 'Editar Dependencia' : 'Nueva Dependencia' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre de la Institución / Dependencia</Label>
              <Input v-model="payerForm.name" />
            </div>
            <div class="space-y-1.5">
              <Label>Tipo de paciente</Label>
              <Select v-model="payerForm.category">
                <option value="particular">Particular</option>
                <option value="convenio">Convenio</option>
                <option value="aseguradora">Aseguradora</option>
              </Select>
            </div>
            <label class="flex items-center gap-2">
              <input
                v-model="payerForm.active"
                type="checkbox"
                class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
              />
              <span class="text-sm text-foreground">Institución Activa</span>
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="savePayer">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: UNIDAD -->
    <Dialog
      v-model:open="branchModal"
      variant="modal"
      :title="branchForm.id ? 'Editar Unidad' : 'Nueva Unidad'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ branchForm.id ? 'Editar Unidad' : 'Nueva Unidad' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre de la unidad</Label>
              <Input v-model="branchForm.name" placeholder="ej. Sucursal Centro / Departamento Pediátrico" />
            </div>
            <div class="space-y-1.5">
              <Label>Dirección (opcional)</Label>
              <Input v-model="branchForm.address" placeholder="Calle, número, colonia…" />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveBranch">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: EQUIPO / SALA -->
    <Dialog
      v-model:open="equipmentModal"
      variant="modal"
      :title="equipmentForm.id ? 'Editar Equipo / Sala' : 'Nuevo Equipo / Sala'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ equipmentForm.id ? 'Editar Equipo / Sala' : 'Nuevo Equipo / Sala' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre del equipo o sala</Label>
              <Input v-model="equipmentForm.name" placeholder="ej. TAC Toshiba 64 / Sala de RX 1" />
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Código (opcional)</Label>
                <Input v-model="equipmentForm.code" placeholder="ej. TAC-01" />
              </div>
              <div class="space-y-1.5">
                <Label>Capacidad simultánea</Label>
                <Input v-model.number="equipmentForm.capacity" type="number" min="1" />
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Unidad</Label>
              <Select v-model="equipmentForm.branch_id">
                <option :value="null">— Selecciona —</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Modalidad (opcional)</Label>
              <Select v-model="equipmentForm.modality_id">
                <option :value="null">— Sin modalidad —</option>
                <option v-for="m in modalities" :key="m.id" :value="m.id">{{ m.name }}</option>
              </Select>
            </div>
            <label class="flex items-center gap-2">
              <input
                v-model="equipmentForm.active"
                type="checkbox"
                class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
              />
              <span class="text-sm text-foreground">Equipo activo (aparece en la agenda)</span>
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveEquipment">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: QUIRÓFANO -->
    <Dialog
      v-model:open="roomModal"
      variant="modal"
      :title="roomForm.id ? 'Editar Quirófano' : 'Nuevo Quirófano'"
      content-class="max-w-md"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ roomForm.id ? 'Editar Quirófano' : 'Nuevo Quirófano' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre del quirófano</Label>
              <Input v-model="roomForm.name" placeholder="ej. Quirófano 1" />
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Código (opcional)</Label>
                <Input v-model="roomForm.code" placeholder="ej. QX-1" />
              </div>
              <div class="space-y-1.5">
                <Label>Orden</Label>
                <Input v-model.number="roomForm.sort_order" type="number" min="0" />
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Unidad</Label>
              <Select v-model="roomForm.branch_id">
                <option :value="null">— Selecciona —</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Color (calendario)</Label>
                <input v-model="roomForm.color" type="color" class="h-9 w-full cursor-pointer rounded-md border border-border bg-transparent" />
              </div>
              <div class="flex items-end">
                <label class="flex items-center gap-2 pb-2">
                  <input
                    v-model="roomForm.active"
                    type="checkbox"
                    class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                  />
                  <span class="text-sm text-foreground">Activo (aparece en AgendaQX)</span>
                </label>
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Notas (opcional)</Label>
              <Input v-model="roomForm.notes" placeholder="ej. Equipado para cirugía mayor / arco en C" />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveRoom">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: PERSONAL QUIRÚRGICO (compartido por los 3 catálogos) -->
    <Dialog v-model:open="staffModal" variant="modal" :title="staffForm.id ? 'Editar' : 'Nuevo'" content-class="max-w-md">
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ staffForm.id ? 'Editar' : 'Nuevo' }} {{ staffTypeLabel(staffForm.type) }}</h2>
          </div>
          <div class="flex-1 space-y-4 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Vincular a usuario del sistema (opcional)</Label>
              <Select v-model="staffForm.user_id" @update:modelValue="onStaffUserLink">
                <option :value="null">— No vinculado (personal externo) —</option>
                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
              </Select>
              <p class="text-[11px] text-muted-foreground">Si la persona ya tiene cuenta en el sistema, vincúlala para no capturar dos veces.</p>
            </div>
            <div class="space-y-1.5">
              <Label>Nombre completo</Label>
              <Input v-model="staffForm.name" placeholder="ej. Dr. Juan Pérez García" />
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Cédula profesional</Label>
                <Input v-model="staffForm.professional_id" placeholder="ej. 1234567" />
              </div>
              <div class="space-y-1.5">
                <Label>Especialidad</Label>
                <Input v-model="staffForm.specialty" :placeholder="staffForm.type === 'nurse' ? 'Instrumentista / Circulante' : 'ej. Cirugía general'" />
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Unidad (opcional)</Label>
              <Select v-model="staffForm.branch_id">
                <option :value="null">— Todas las unidades —</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <label class="flex items-center gap-2">
              <input v-model="staffForm.active" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring" />
              <span class="text-sm text-foreground">Activo (aparece en los selects de AgendaQX)</span>
            </label>

            <!-- Firma autógrafa (PNG) — se empalma en los impresos (nota Qx / anestesia) -->
            <div class="space-y-1.5 rounded-lg border border-border bg-muted/40 p-3">
              <Label>Firma autógrafa (PNG)</Label>
              <div v-if="staffForm.id && editingStaffHasSignature" class="mb-1.5 flex items-center gap-2">
                <img :src="staffSignatureUrl(staffForm.type, staffForm.id)" alt="Firma" class="h-12 w-auto rounded border border-border bg-white object-contain p-1" />
                <span class="text-[11px] text-muted-foreground">Firma cargada · subir otra la reemplaza.</span>
              </div>
              <input type="file" accept="image/png,image/jpeg" @change="onStaffSignature"
                class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-primary file:px-3 file:py-2 file:text-sm file:font-medium file:text-white hover:file:opacity-90" />
              <p class="text-[11px] text-muted-foreground">Sube un <strong>PNG con fondo transparente</strong> para que se empalme limpio sobre la línea de firma al imprimir. La firma de certificado digital se configurará después.</p>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveStaff"><Save class="h-4 w-4" /> Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: MÉDICO TRATANTE -->
    <Dialog v-model:open="doctorModal" variant="modal" :title="doctorForm.id ? 'Editar' : 'Nuevo'" content-class="max-w-md">
      <template #default="{ close }">
        <div class="flex max-h-[85vh] flex-col">
          <div class="border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ doctorForm.id ? 'Editar' : 'Nuevo' }} médico tratante</h2>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-4">
            <div class="space-y-1.5"><Label>Nombre completo</Label><Input v-model="doctorForm.name" placeholder="ej. Dr. Juan Pérez García" /></div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Cédula profesional</Label><Input v-model="doctorForm.professional_id" placeholder="ej. 1234567" /></div>
              <div class="space-y-1.5"><Label>Especialidad</Label><Input v-model="doctorForm.specialty" placeholder="ej. Cirugía plástica" /></div>
            </div>
            <label class="flex items-center gap-2">
              <input v-model="doctorForm.active" type="checkbox" class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring" />
              <span class="text-sm text-foreground">Activo</span>
            </label>
            <div class="space-y-1.5 rounded-lg border border-border bg-muted/40 p-3">
              <Label>Firma autógrafa (PNG)</Label>
              <div v-if="doctorForm.id && editingDoctorHasSignature" class="mb-1.5 flex items-center gap-2">
                <img :src="`/catalogs/doctors/${doctorForm.id}/signature`" alt="Firma" class="h-12 w-auto rounded border border-border bg-white object-contain p-1" />
                <span class="text-[11px] text-muted-foreground">Firma cargada · subir otra la reemplaza.</span>
              </div>
              <input type="file" accept="image/png,image/jpeg" @change="onDoctorSignature"
                class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-primary file:px-3 file:py-2 file:text-sm file:font-medium file:text-white hover:file:opacity-90" />
              <p class="text-[11px] text-muted-foreground">PNG con fondo transparente para empalmar en impresos.</p>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveDoctor"><Save class="h-4 w-4" /> Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: USUARIO -->
    <Dialog
      v-model:open="userModal"
      variant="modal"
      :title="userForm.id ? 'Editar Usuario' : 'Nuevo Usuario'"
      content-class="max-w-xl"
    >
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ userForm.id ? 'Editar Usuario' : 'Nuevo Usuario' }}
            </h2>
          </div>

          <div class="flex-1 overflow-y-auto px-6 py-5">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div class="space-y-1.5 sm:col-span-2">
                <Label>Nombre Completo</Label>
                <Input v-model="userForm.name" />
              </div>
              <div class="space-y-1.5">
                <Label>Correo Electrónico</Label>
                <Input v-model="userForm.email" type="email" />
              </div>
              <div class="space-y-1.5">
                <Label>Contraseña</Label>
                <Input
                  v-model="userForm.password"
                  type="password"
                  :placeholder="userForm.id ? 'Dejar en blanco para conservar' : 'Mínimo 6 caracteres'"
                />
              </div>
              <div class="space-y-1.5">
                <Label>Rol del Sistema</Label>
                <Select v-model="userForm.role">
                  <option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Unidad</Label>
                <Select v-model="userForm.branch_id">
                  <option :value="null">Todas</option>
                  <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </Select>
              </div>

              <div class="space-y-1.5">
                <Label>Cédula Profesional</Label>
                <Input
                  v-model="userForm.professional_id"
                  placeholder="Solo médicos que firman reportes"
                />
                <p class="text-xs text-muted-foreground">Se imprime bajo la firma en el PDF de resultados.</p>
              </div>
              <div class="space-y-1.5">
                <Label>Firma Digitalizada</Label>
                <input
                  type="file"
                  accept="image/png,image/jpeg"
                  class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border file:border-border file:bg-muted file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-foreground hover:file:bg-muted/70"
                  @change="onSignatureSelected"
                />
                <p class="text-xs text-muted-foreground">
                  PNG o JPG, máx. 2 MB.
                  <span v-if="userForm.id && editingUserHasSignature">Ya hay una firma cargada; subir otra la reemplaza.</span>
                </p>
              </div>

              <label class="flex items-center gap-2">
                <input
                  v-model="userForm.show_kpis"
                  type="checkbox"
                  class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                />
                <span class="text-sm text-foreground">Recibe KPIs de Inicio</span>
              </label>
              <label class="flex items-center gap-2">
                <input
                  v-model="userForm.active"
                  type="checkbox"
                  class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                />
                <span class="text-sm text-foreground">Usuario Activo</span>
              </label>
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveUser">
              <Save class="h-4 w-4" />
              Guardar
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: PIN DE SEGURIDAD -->
    <Dialog
      v-model:open="pinModal"
      variant="modal"
      title="Actualizar PIN de Seguridad"
      content-class="max-w-sm"
    >
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Actualizar PIN de Seguridad</h2>
            <p class="mt-1 text-sm text-muted-foreground">
              Código único de 4 dígitos para autorizaciones de cobro en recepción.
            </p>
          </div>

          <div class="flex-1 px-6 py-5">
            <div class="space-y-1.5">
              <Label>Código PIN</Label>
              <Input
                v-model="pinForm.pin"
                maxlength="4"
                inputmode="numeric"
                class="text-center font-mono text-xl font-semibold tracking-[0.4em] tabular-nums"
              />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="savePin">
              <Save class="h-4 w-4" />
              Guardar PIN
            </Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>

<script>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import {
  Stethoscope, Handshake, MonitorSpeaker, Building2, Users, Search, Plus, UserPlus, Pencil, Save, Scissors, Syringe, HeartPulse,
  ChevronDown, ChevronRight, CheckCircle2, MinusCircle, AlertTriangle, Trash2,
  Eye, EyeOff, KeyRound,
} from 'lucide-vue-next';
import { Card } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { Dialog } from '@/Components/ui/dialog';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';

export default {
  components: {
    AppLayout,
    Stethoscope, Handshake, MonitorSpeaker, Building2, Users, Search, Plus, UserPlus, Pencil, Save, Scissors, Syringe, HeartPulse,
    ChevronDown, ChevronRight, CheckCircle2, MinusCircle, AlertTriangle, Trash2,
    Eye, EyeOff, KeyRound,
    Card, Button, Badge, Input, Label, Select,
    Table, TableHeader, TableBody, TableRow, TableHead, TableCell,
    Dialog, Tabs, TabsList, TabsTrigger, TabsContent,
  },
  props: {
    studyTypes: Array,
    payers: Array,
    materials: Array,
    users: Array,
    modalities: Array,
    branches: Array,
    equipment: Array,
    operatingRooms: { type: Array, default: () => [] },
    doctors: { type: Array, default: () => [] },
    surgeons: { type: Array, default: () => [] },
    anesthesiologists: { type: Array, default: () => [] },
    nurses: { type: Array, default: () => [] },
    quirofanoEnabled: { type: Boolean, default: false },
    pricesMap: Object,
    roles: Array,
    successMessage: String,
    errorMessage: String,
    initialTab: {
      type: String,
      default: 'services'
    }
  },
  data() {
    return {
      activeTab: this.initialTab || 'services',
      searchService: '',
      searchPayer: '',
      searchBranch: '',
      searchEquipment: '',
      searchRoom: '',
      searchStaff: '',
      searchDoctor: '',
      doctorModal: false,
      editingDoctorHasSignature: false,
      doctorForm: { id: null, name: '', professional_id: '', specialty: '', active: true, signature: null },
      staffModal: false,
      staffForm: {
        id: null, type: 'surgeon', name: '', professional_id: '', specialty: '',
        branch_id: null, user_id: null, active: true,
      },
      searchUser: '',
      expandedServices: {},

      // Modals
      serviceModal: false,
      payerModal: false,
      branchModal: false,
      equipmentModal: false,
      roomModal: false,
      userModal: false,
      pinModal: false,
      roomForm: {
        id: null,
        branch_id: null,
        name: '',
        code: '',
        color: '',
        sort_order: 0,
        active: true,
        notes: '',
      },

      // Forms
      serviceForm: {
        id: null,
        name: '',
        modality_id: null,
        is_interpretable: true,
        active: true,
        prices: {},
        materials: [] // BOM: [{material_id, quantity}]
      },
      bomDraft: { material_id: null, quantity: 1 },
      payerForm: {
        id: null,
        name: '',
        active: true,
        category: 'convenio'
      },
      equipmentForm: {
        id: null,
        name: '',
        code: '',
        modality_id: null,
        branch_id: null,
        capacity: 1,
        active: true
      },
      branchForm: {
        id: null,
        name: '',
        address: ''
      },
      userForm: {
        id: null,
        name: '',
        email: '',
        password: '',
        role: null,
        branch_id: null,
        show_kpis: true,
        active: true,
        // Cédula profesional y firma autógrafa del médico (PDF de resultados)
        professional_id: '',
        signature: null
      },
      editingUserHasSignature: false,
      editingStaffHasSignature: false,
      pinForm: {
        user_id: null,
        pin: ''
      }
    };
  },
  computed: {
    // Capacidades por vista (Configuración → Usuarios y permisos). El backend bloquea con cap:.
    caps() {
      return this.$page.props.auth?.caps?.['menu.catalogos'] ?? {};
    },
    canCreate() {
      return this.caps.crear !== false;
    },
    canEdit() {
      return this.caps.editar !== false;
    },
    canDelete() {
      return this.caps.eliminar !== false;
    },
    filteredServices() {
      if (!this.searchService) return this.studyTypes;
      const term = this.searchService.toLowerCase();
      return this.studyTypes.filter(s =>
        s.name.toLowerCase().includes(term) ||
        s.modality?.name.toLowerCase().includes(term)
      );
    },
    filteredPayers() {
      if (!this.searchPayer) return this.payers;
      const term = this.searchPayer.toLowerCase();
      return this.payers.filter(p => p.name.toLowerCase().includes(term));
    },
    filteredBranches() {
      if (!this.searchBranch) return this.branches;
      const term = this.searchBranch.toLowerCase();
      return this.branches.filter(b =>
        b.name.toLowerCase().includes(term) ||
        (b.address || '').toLowerCase().includes(term)
      );
    },
    filteredEquipment() {
      if (!this.searchEquipment) return this.equipment;
      const term = this.searchEquipment.toLowerCase();
      return this.equipment.filter(e =>
        e.name.toLowerCase().includes(term) ||
        (e.code || '').toLowerCase().includes(term) ||
        (e.branch?.name || '').toLowerCase().includes(term) ||
        (e.modality?.name || '').toLowerCase().includes(term)
      );
    },
    filteredRooms() {
      if (!this.searchRoom) return this.operatingRooms;
      const term = this.searchRoom.toLowerCase();
      return this.operatingRooms.filter(r =>
        r.name.toLowerCase().includes(term) ||
        (r.code || '').toLowerCase().includes(term) ||
        (r.branch?.name || '').toLowerCase().includes(term)
      );
    },
    filteredDoctors() {
      if (!this.searchDoctor) return this.doctors;
      const term = this.searchDoctor.toLowerCase();
      return this.doctors.filter((d) =>
        (d.name || '').toLowerCase().includes(term) ||
        (d.professional_id || '').toLowerCase().includes(term) ||
        (d.specialty || '').toLowerCase().includes(term)
      );
    },
    filteredSurgeons() { return this.filterStaffList(this.surgeons); },
    filteredAnesthesiologists() { return this.filterStaffList(this.anesthesiologists); },
    filteredNurses() { return this.filterStaffList(this.nurses); },
    filteredUsers() {
      if (!this.searchUser) return this.users;
      const term = this.searchUser.toLowerCase();
      return this.users.filter(u =>
        u.name.toLowerCase().includes(term) ||
        u.email.toLowerCase().includes(term)
      );
    }
  },
  methods: {
    formatMoney(val) {
      return parseFloat(val || 0).toLocaleString('es-MX', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
      });
    },
    user_role_label(roleVal) {
      const match = this.roles.find(r => r.value === parseInt(roleVal));
      return match ? match.label : 'Rol ' + roleVal;
    },
    toggleService(serviceId) {
      this.expandedServices[serviceId] = !this.expandedServices[serviceId];
    },
    // Precio "General" mostrado en la columna principal: usa la dependencia
    // marcada como pública/general si existe, si no el primer precio disponible.
    generalPrice(serviceId) {
      const prices = this.pricesMap[serviceId];
      if (!prices) return 0;
      // Buscar una dependencia tipo "Público / General"
      const generalPayer = this.payers.find(p => /p[uú]blico|general/i.test(p.name));
      if (generalPayer && prices[generalPayer.id] != null) {
        return prices[generalPayer.id];
      }
      const firstValue = Object.values(prices).find(v => v != null);
      return firstValue ?? 0;
    },
    // Lista de precios por convenio para un servicio: [{ payerId, payerName, price }]
    payerPrices(serviceId) {
      const prices = this.pricesMap[serviceId];
      if (!prices) return [];
      return this.payers
        .filter(p => prices[p.id] != null)
        .map(p => ({ payerId: p.id, payerName: p.name, price: prices[p.id] }));
    },
    logout() {
      router.post('/logout');
    },

    // Services methods
    openServiceModal(service = null) {
      if (service) {
        this.serviceForm.id = service.id;
        this.serviceForm.name = service.name;
        this.serviceForm.modality_id = service.modality_id;
        this.serviceForm.is_interpretable = !!service.is_interpretable;
        this.serviceForm.active = !!service.active;

        // Populate existing prices
        const currentPrices = {};
        this.payers.forEach(p => {
          currentPrices[p.id] = this.pricesMap[service.id]?.[p.id] || '';
        });
        this.serviceForm.prices = currentPrices;
        // BOM existente del servicio (viene eager-loaded con pivot.quantity)
        this.serviceForm.materials = (service.materials || []).map(m => ({
          material_id: m.id,
          quantity: parseFloat(m.pivot?.quantity ?? 1),
        }));
      } else {
        this.serviceForm.id = null;
        this.serviceForm.name = '';
        this.serviceForm.modality_id = this.modalities[0]?.id || null;
        this.serviceForm.is_interpretable = true;
        this.serviceForm.active = true;

        const emptyPrices = {};
        this.payers.forEach(p => { emptyPrices[p.id] = ''; });
        this.serviceForm.prices = emptyPrices;
        this.serviceForm.materials = [];
      }
      this.bomDraft = { material_id: null, quantity: 1 };
      this.serviceModal = true;
    },
    saveService() {
      router.post('/catalogs/services', this.serviceForm, {
        onSuccess: () => {
          this.serviceModal = false;
        }
      });
    },
    // BOM de insumos por servicio
    addBomItem() {
      const id = this.bomDraft.material_id;
      const qty = parseFloat(this.bomDraft.quantity) || 0;
      if (!id || qty <= 0) return;
      const existing = this.serviceForm.materials.find(m => m.material_id === id);
      if (existing) existing.quantity = qty;
      else this.serviceForm.materials.push({ material_id: id, quantity: qty });
      this.bomDraft = { material_id: null, quantity: 1 };
    },
    materialName(id) {
      return (this.materials || []).find(m => m.id === id)?.name ?? `Insumo #${id}`;
    },

    // Payers methods
    openPayerModal(payer = null) {
      if (payer) {
        this.payerForm.id = payer.id;
        this.payerForm.name = payer.name;
        this.payerForm.active = !!payer.active;
        this.payerForm.category = payer.category || 'convenio';
      } else {
        this.payerForm.id = null;
        this.payerForm.name = '';
        this.payerForm.active = true;
        this.payerForm.category = 'convenio';
      }
      this.payerModal = true;
    },
    payerCategoryLabel(category) {
      return { particular: 'Particular', convenio: 'Convenio', aseguradora: 'Aseguradora' }[category] || 'Convenio';
    },
    savePayer() {
      router.post('/catalogs/payers', this.payerForm, {
        onSuccess: () => {
          this.payerModal = false;
        }
      });
    },

    // Unidad (branch) methods
    openBranchModal(branch = null) {
      if (branch) {
        this.branchForm.id = branch.id;
        this.branchForm.name = branch.name;
        this.branchForm.address = branch.address || '';
      } else {
        this.branchForm.id = null;
        this.branchForm.name = '';
        this.branchForm.address = '';
      }
      this.branchModal = true;
    },
    saveBranch() {
      router.post('/catalogs/branches', this.branchForm, {
        onSuccess: () => {
          this.branchModal = false;
        }
      });
    },
    deleteBranch(branch) {
      if (!confirm(`¿Eliminar la unidad "${branch.name}"? Esta acción no se puede deshacer.`)) return;
      router.delete(`/catalogs/branches/${branch.id}`, { preserveScroll: true });
    },

    // Equipment / Sala methods
    openEquipmentModal(equipment = null) {
      if (equipment) {
        this.equipmentForm.id = equipment.id;
        this.equipmentForm.name = equipment.name;
        this.equipmentForm.code = equipment.code || '';
        this.equipmentForm.modality_id = equipment.modality_id ?? null;
        this.equipmentForm.branch_id = equipment.branch_id ?? null;
        this.equipmentForm.capacity = equipment.capacity ?? 1;
        this.equipmentForm.active = !!equipment.active;
      } else {
        this.equipmentForm.id = null;
        this.equipmentForm.name = '';
        this.equipmentForm.code = '';
        this.equipmentForm.modality_id = null;
        this.equipmentForm.branch_id = this.branches[0]?.id ?? null;
        this.equipmentForm.capacity = 1;
        this.equipmentForm.active = true;
      }
      this.equipmentModal = true;
    },
    saveEquipment() {
      router.post('/catalogs/equipment', this.equipmentForm, {
        onSuccess: () => {
          this.equipmentModal = false;
        }
      });
    },

    // Quirófano methods (AgendaQX)
    openRoomModal(room = null) {
      if (room) {
        this.roomForm.id = room.id;
        this.roomForm.branch_id = room.branch_id ?? null;
        this.roomForm.name = room.name;
        this.roomForm.code = room.code || '';
        this.roomForm.color = room.color || '';
        this.roomForm.sort_order = room.sort_order ?? 0;
        this.roomForm.active = !!room.active;
        this.roomForm.notes = room.notes || '';
      } else {
        this.roomForm.id = null;
        this.roomForm.branch_id = this.branches[0]?.id ?? null;
        this.roomForm.name = '';
        this.roomForm.code = '';
        this.roomForm.color = '';
        this.roomForm.sort_order = 0;
        this.roomForm.active = true;
        this.roomForm.notes = '';
      }
      this.roomModal = true;
    },
    saveRoom() {
      router.post('/catalogs/operating-rooms', this.roomForm, {
        onSuccess: () => {
          this.roomModal = false;
        }
      });
    },

    // Personal quirúrgico (cirujanos / anestesiólogos / enfermeras) — UI compartida, tablas separadas.
    filterStaffList(list) {
      if (!this.searchStaff) return list;
      const term = this.searchStaff.toLowerCase();
      return list.filter(s =>
        (s.name || '').toLowerCase().includes(term) ||
        (s.professional_id || '').toLowerCase().includes(term) ||
        (s.specialty || '').toLowerCase().includes(term)
      );
    },
    staffTypeLabel(type) {
      return { surgeon: 'Cirujano', anesthesiologist: 'Anestesiólogo', nurse: 'Enfermera/o' }[type] || 'Personal';
    },
    openStaffModal(type, item = null) {
      if (item) {
        this.staffForm = {
          id: item.id, type,
          name: item.name, professional_id: item.professional_id || '', specialty: item.specialty || '',
          branch_id: item.branch_id ?? null, user_id: item.user_id ?? null, active: !!item.active,
          signature: null,
        };
        this.editingStaffHasSignature = !!item.signature_path;
      } else {
        this.staffForm = { id: null, type, name: '', professional_id: '', specialty: '', branch_id: null, user_id: null, active: true, signature: null };
        this.editingStaffHasSignature = false;
      }
      this.staffModal = true;
    },
    onStaffSignature(e) { this.staffForm.signature = e.target.files?.[0] || null; },
    staffSignatureUrl(type, id) { return `/catalogs/staff/${type}/${id}/signature`; },
    onStaffUserLink() {
      // Si se vincula a un usuario del sistema, prellenar nombre/cédula sin recapturar.
      const u = this.users.find(x => x.id === this.staffForm.user_id);
      if (u) {
        if (!this.staffForm.name) this.staffForm.name = u.name;
        if (!this.staffForm.professional_id && u.professional_id) this.staffForm.professional_id = u.professional_id;
      }
    },
    saveStaff() {
      router.post('/catalogs/staff', this.staffForm, {
        forceFormData: true, // incluye la firma (File) como multipart
        onSuccess: () => { this.staffModal = false; }
      });
    },

    // Médicos tratantes (Doctor)
    openDoctorModal(doctor = null) {
      if (doctor) {
        this.doctorForm = { id: doctor.id, name: doctor.name, professional_id: doctor.professional_id || '', specialty: doctor.specialty || '', active: !!doctor.active, signature: null };
        this.editingDoctorHasSignature = !!doctor.signature_path;
      } else {
        this.doctorForm = { id: null, name: '', professional_id: '', specialty: '', active: true, signature: null };
        this.editingDoctorHasSignature = false;
      }
      this.doctorModal = true;
    },
    onDoctorSignature(e) { this.doctorForm.signature = e.target.files?.[0] || null; },
    saveDoctor() {
      router.post('/catalogs/doctors', this.doctorForm, {
        forceFormData: true,
        onSuccess: () => { this.doctorModal = false; }
      });
    },

    // Users methods
    openUserModal(user = null) {
      if (user) {
        this.userForm.id = user.id;
        this.userForm.name = user.name;
        this.userForm.email = user.email;
        this.userForm.password = '';
        this.userForm.role = typeof user.role === 'object' ? user.role.value : parseInt(user.role);
        this.userForm.branch_id = user.branch_id;
        this.userForm.show_kpis = !!user.show_kpis;
        this.userForm.active = !!user.active;
        this.userForm.professional_id = user.professional_id || '';
        this.userForm.signature = null;
        this.editingUserHasSignature = !!user.signature_path;
      } else {
        this.userForm.id = null;
        this.userForm.name = '';
        this.userForm.email = '';
        this.userForm.password = '';
        this.userForm.role = this.roles[0]?.value || null;
        this.userForm.branch_id = null;
        this.userForm.show_kpis = true;
        this.userForm.active = true;
        this.userForm.professional_id = '';
        this.userForm.signature = null;
        this.editingUserHasSignature = false;
      }
      this.userModal = true;
    },
    onSignatureSelected(e) {
      // Imagen de la firma autógrafa; Inertia detecta el File y envía multipart/form-data.
      this.userForm.signature = e.target.files?.[0] || null;
    },
    saveUser() {
      router.post('/catalogs/users', this.userForm, {
        forceFormData: !!this.userForm.signature,
        onSuccess: () => {
          this.userModal = false;
        }
      });
    },

    // Security PIN methods
    openPinModal(user) {
      this.pinForm.user_id = user.id;
      this.pinForm.pin = user.pin || '';
      this.pinModal = true;
    },
    savePin() {
      router.post(`/catalogs/users/${this.pinForm.user_id}/pin`, {
        pin: this.pinForm.pin
      }, {
        onSuccess: () => {
          this.pinModal = false;
        }
      });
    }
  }
};
</script>
