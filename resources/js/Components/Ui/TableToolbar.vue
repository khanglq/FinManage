<template>
    <div class="table-toolbar" data-testid="table-toolbar">
        <div class="table-toolbar-primary">
            <slot name="primary" />
        </div>
        <div class="table-toolbar-secondary">
            <slot />
        </div>
    </div>
</template>
