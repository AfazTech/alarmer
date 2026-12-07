<script setup lang="ts">
import Shell from '../components/Shell.vue';
defineProps<{csrf:string}>();
</script>
<template><Shell><section><h1>Sign in</h1><form action="/login" method="post"><input type="hidden" name="_token" :value="csrf"><label>Email <input type="email" name="email" required autocomplete="username"></label><label>Password <input type="password" name="password" required autocomplete="current-password"></label><button>Sign in</button></form></section></Shell></template>
